<?php

namespace Tests\Feature\Feature\Master;

use App\Models\Location;
use App\Models\Machine;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\Master\PmChecksheetService;
use App\Services\PM\PmScheduleDateReconciler;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class PmChecksheetScheduleReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        // Kunci tanggal bisnis agar fixture rekonsiliasi tetap deterministik.
        Carbon::setTestNow(Carbon::parse('2026-07-15 00:00:00', 'Asia/Jakarta'));

        $this->admin = User::query()->create([
            'name' => 'Admin PRIME',
            'username' => 'admin.schedule',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);
        $this->operator = User::query()->create([
            'name' => 'Operator PRIME',
            'username' => 'operator.schedule',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
        $this->location = Location::query()->create([
            'location_code' => 'LOC-SCHEDULE',
            'location_name' => 'Schedule Line',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_preview_is_scoped_and_does_not_write_schedule_dates(): void
    {
        $checksheet = $this->createChecksheet();
        $schedule = $this->createSchedule($checksheet, 'MC-PREVIEW');
        $otherSchedule = $this->createSchedule($this->createChecksheet('PM-OTHER'), 'MC-OTHER');
        $this->createScheduleDate($schedule, '2026-05-01');

        $preview = app(PmChecksheetService::class)->previewScheduleDates($checksheet);

        $this->assertSame(1, $preview['selected']);
        $this->assertSame(4, $preview['totals']['created']);
        // Baris sebelum batas materialisasi dipertahankan, bukan dihapus.
        $this->assertSame(0, $preview['totals']['removed']);
        $this->assertSame(0, $preview['totals']['conflicts']);
        $this->assertSame(1, PmScheduleDate::withTrashed()->where('pm_schedule_id', $schedule->id)->count());
        $this->assertSame(0, PmScheduleDate::withTrashed()->where('pm_schedule_id', $otherSchedule->id)->count());
    }

    public function test_admin_sees_ready_preview_with_machine_identity_and_apply_form(): void
    {
        $checksheet = $this->createChecksheet();
        $this->createSchedule($checksheet, 'MC-READY');

        $this->actingAsPrime($this->admin)
            ->get(route('master-checksheet.show', $checksheet->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Show')
                ->where('machines.0.code', 'MC-READY')
                ->has('machines.0.schedules', 1)
                ->missing('reconcile')
                ->reloadOnly('reconcile', fn (Assert $reload) => $reload
                    ->where('reconcile.state', 'ready')
                    ->where('reconcile.can_apply', true)
                    ->etc()
                )
                ->etc()
            );
    }

    public function test_admin_can_apply_all_checksheet_schedule_dates_and_writes_one_activity_log(): void
    {
        $checksheet = $this->createChecksheet();
        $first = $this->createSchedule($checksheet, 'MC-FIRST');
        $second = $this->createSchedule($checksheet, 'MC-SECOND');

        $this->actingAsPrime($this->admin)
            ->post(route('master-checksheet.reconcile-schedule-dates', $checksheet->id), ['confirmed' => 1])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id))
            ->assertSessionHas('flash_success');

        $this->assertScheduleDates($first, $this->expectedDates());
        $this->assertScheduleDates($second, $this->expectedDates());
        $this->assertSame(1, UserActivityLog::query()
            ->where('module_name', 'master_checksheet')
            ->where('action', 'reconcile_schedule_dates')
            ->where('record_id', $checksheet->id)
            ->count());
    }

    public function test_conflicts_render_a_warning_and_block_apply_without_writes(): void
    {
        $checksheet = $this->createChecksheet();
        $schedule = $this->createSchedule($checksheet, 'MC-CONFLICT');
        $conflict = $this->createScheduleDate($schedule, '2026-08-07', 'waiting_review');
        $conflict->delete();

        $this->actingAsPrime($this->admin)
            ->get(route('master-checksheet.show', $checksheet->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Show')
                ->missing('reconcile')
                ->reloadOnly('reconcile', fn (Assert $reload) => $reload
                    ->where('reconcile.state', 'conflict')
                    ->where('reconcile.can_apply', false)
                    ->where('reconcile.message', 'Konflik jadwal ditemukan. Sinkronisasi tidak dapat diterapkan sampai seluruh tanggal terlindungi ditinjau.')
                    ->etc()
                )
                ->etc()
            );
        $this->actingAsPrime($this->admin)
            ->post(route('master-checksheet.reconcile-schedule-dates', $checksheet->id), ['confirmed' => 1])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id))
            ->assertSessionHas('flash_error');

        $this->assertScheduleDates($schedule, []);
        $this->assertTrue(PmScheduleDate::withTrashed()->findOrFail($conflict->id)->trashed());
    }

    public function test_inactive_and_empty_checksheet_states_cannot_be_applied(): void
    {
        $inactive = $this->createChecksheet('PM-INACTIVE', false);
        $this->createSchedule($inactive, 'MC-INACTIVE');
        $empty = $this->createChecksheet('PM-EMPTY');

        $this->actingAsPrime($this->admin)
            ->get(route('master-checksheet.show', $inactive->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Show')
                ->missing('reconcile')
                ->reloadOnly('reconcile', fn (Assert $reload) => $reload
                    ->where('reconcile.state', 'inactive')
                    ->where('reconcile.can_apply', false)
                    ->etc()
                )
                ->etc()
            );
        $this->actingAsPrime($this->admin)
            ->post(route('master-checksheet.reconcile-schedule-dates', $inactive->id), ['confirmed' => 1])
            ->assertRedirect(route('master-checksheet.show', $inactive->id))
            ->assertSessionHas('flash_error');
        $this->actingAsPrime($this->admin)
            ->get(route('master-checksheet.show', $empty->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Show')
                ->missing('reconcile')
                ->reloadOnly('reconcile', fn (Assert $reload) => $reload
                    ->where('reconcile.state', 'empty')
                    ->where('reconcile.can_apply', false)
                    ->etc()
                )
                ->etc()
            );
        $this->actingAsPrime($this->admin)
            ->post(route('master-checksheet.reconcile-schedule-dates', $empty->id), ['confirmed' => 1])
            ->assertRedirect(route('master-checksheet.show', $empty->id))
            ->assertSessionHas('flash_error');
    }

    public function test_no_actionable_changes_are_rejected_without_an_activity_log(): void
    {
        $checksheet = $this->createChecksheet();
        $schedule = $this->createSchedule($checksheet, 'MC-NOOP');
        app(PmScheduleDateReconciler::class)->reconcile($schedule);

        $this->actingAsPrime($this->admin)
            ->get(route('master-checksheet.show', $checksheet->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Show')
                ->missing('reconcile')
                ->reloadOnly('reconcile', fn (Assert $reload) => $reload
                    ->where('reconcile.state', 'unchanged')
                    ->where('reconcile.can_apply', false)
                    ->etc()
                )
                ->etc()
            );
        $this->actingAsPrime($this->admin)
            ->post(route('master-checksheet.reconcile-schedule-dates', $checksheet->id), ['confirmed' => 1])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id))
            ->assertSessionHas('flash_error');

        $this->assertSame(0, UserActivityLog::query()
            ->where('action', 'reconcile_schedule_dates')
            ->count());
    }

    public function test_apply_is_scoped_to_the_requested_checksheet(): void
    {
        $checksheet = $this->createChecksheet();
        $selected = $this->createSchedule($checksheet, 'MC-SELECTED');
        $other = $this->createSchedule($this->createChecksheet('PM-OTHER'), 'MC-UNSELECTED');

        $this->actingAsPrime($this->admin)
            ->post(route('master-checksheet.reconcile-schedule-dates', $checksheet->id), ['confirmed' => 1])
            ->assertRedirect();

        $this->assertScheduleDates($selected, $this->expectedDates());
        $this->assertScheduleDates($other, []);
    }

    public function test_apply_rolls_back_every_schedule_when_one_reconciliation_fails(): void
    {
        $checksheet = $this->createChecksheet();
        $first = $this->createSchedule($checksheet, 'MC-ROLLBACK-1');
        $second = $this->createSchedule($checksheet, 'MC-ROLLBACK-2');
        $event = 'eloquent.creating: '.PmScheduleDate::class;
        Event::listen($event, function (PmScheduleDate $date) use ($second): void {
            if ($date->pm_schedule_id === $second->id) {
                throw new RuntimeException('Injected checksheet reconciliation failure.');
            }
        });

        try {
            $this->actingAsPrime($this->admin)
                ->post(route('master-checksheet.reconcile-schedule-dates', $checksheet->id), ['confirmed' => 1])
                ->assertRedirect(route('master-checksheet.show', $checksheet->id))
                ->assertSessionHas('flash_error', 'Terjadi kesalahan saat menerapkan sinkronisasi jadwal PM. Silakan coba lagi.');
        } finally {
            Event::forget($event);
        }

        $this->assertScheduleDates($first, []);
        $this->assertScheduleDates($second, []);
    }

    public function test_apply_requires_confirmation_without_mutating_schedule_dates(): void
    {
        $checksheet = $this->createChecksheet();
        $schedule = $this->createSchedule($checksheet, 'MC-CONFIRM');

        $this->actingAsPrime($this->admin)
            ->from(route('master-checksheet.show', $checksheet->id))
            ->post(route('master-checksheet.reconcile-schedule-dates', $checksheet->id))
            ->assertRedirect(route('master-checksheet.show', $checksheet->id))
            ->assertSessionHasErrors('confirmed');

        $this->assertScheduleDates($schedule, []);
    }

    public function test_only_admin_can_apply_schedule_reconciliation(): void
    {
        $checksheet = $this->createChecksheet();
        $schedule = $this->createSchedule($checksheet, 'MC-AUTH');

        $this->actingAsPrime($this->operator)
            ->post(route('master-checksheet.reconcile-schedule-dates', $checksheet->id))
            ->assertRedirect('/403');

        $this->assertScheduleDates($schedule, []);
    }

    public function test_update_to_inactive_preserves_existing_occurrences_without_materializing_new_ones(): void
    {
        $checksheet = $this->createChecksheet();
        $schedule = $this->createSchedule($checksheet, 'MC-STATUS-OFF');
        $this->createScheduleDate($schedule, '2026-08-07');

        app(PmChecksheetService::class)->update(
            $this->serviceRequest($checksheet),
            $checksheet,
            $this->updatePayload($checksheet, $this->wizardPayload($schedule), false),
        );

        $this->assertFalse((bool) $checksheet->fresh()->is_active);
        $this->assertScheduleDates($schedule, ['2026-08-07']);
    }

    public function test_inactive_checksheet_new_schedule_materializes_no_occurrences(): void
    {
        $checksheet = $this->createChecksheet('PM-STATUS-NEW-OFF', false);
        $machine = Machine::query()->create([
            'location_id' => $this->location->id,
            'machine_code' => 'MC-STATUS-NEW-OFF',
            'machine_name' => 'MC-STATUS-NEW-OFF',
            'qr_token' => 'mc-status-new-off',
            'is_active' => true,
        ]);
        $assignment = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $machine->id,
        ]);

        app(PmChecksheetService::class)->update(
            $this->serviceRequest($checksheet),
            $checksheet,
            $this->updatePayload(
                $checksheet,
                [
                    'selected_machine_ids' => [(int) $machine->id],
                    'parts' => [(int) $machine->id => []],
                    'standards' => [],
                    'schedule' => [
                        ...$this->wizardSchedule(),
                        'operational_from' => '2026-08-01',
                    ],
                ],
                false,
            ),
        );

        $schedule = PmSchedule::query()
            ->where('pm_checksheet_machine_id', $assignment->id)
            ->firstOrFail();

        $this->assertSame(0, PmScheduleDate::query()->where('pm_schedule_id', $schedule->id)->count());
    }

    public function test_update_to_active_materializes_occurrences_from_target_status(): void
    {
        $checksheet = $this->createChecksheet('PM-STATUS-ON', false);
        $schedule = $this->createSchedule($checksheet, 'MC-STATUS-ON');

        app(PmChecksheetService::class)->update(
            $this->serviceRequest($checksheet),
            $checksheet,
            $this->updatePayload($checksheet, $this->wizardPayload($schedule), true),
        );

        $this->assertTrue((bool) $checksheet->fresh()->is_active);
        $this->assertScheduleDates($schedule, $this->expectedDates());
    }

    public function test_update_locks_assigned_and_selected_machines_in_ascending_order(): void
    {
        $checksheet = $this->createChecksheet();
        $first = $this->createSchedule($checksheet, 'MC-LOCK-1');
        $second = $this->createSchedule($checksheet, 'MC-LOCK-2');
        $third = $this->createSchedule($checksheet, 'MC-LOCK-3');

        $firstId = (int) $first->checksheetMachine->machine_id;
        $secondId = (int) $second->checksheetMachine->machine_id;
        $thirdId = (int) $third->checksheetMachine->machine_id;
        $sortedIds = [$firstId, $secondId, $thirdId];
        sort($sortedIds, SORT_NUMERIC);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        try {
            app(PmChecksheetService::class)->update(
                $this->serviceRequest($checksheet),
                $checksheet,
                $this->updatePayload(
                    $checksheet,
                    $this->wizardPayload($third, [$thirdId, $firstId]),
                    true,
                ),
                [$secondId],
            );
        } finally {
            DB::connection()->disableQueryLog();
        }

        $machineQueries = $this->machineLockQueries();
        $this->assertCount(1, $machineQueries);
        $this->assertSame($sortedIds, array_map('intval', $machineQueries[0]['bindings']));
        $this->assertTrue((bool) $checksheet->fresh()->is_active);
    }

    public function test_status_update_rolls_back_materialization_and_status_together(): void
    {
        $checksheet = $this->createChecksheet('PM-STATUS-ROLLBACK', false);
        $schedule = $this->createSchedule($checksheet, 'MC-STATUS-ROLLBACK');
        $event = 'eloquent.creating: '.PmScheduleDate::class;
        $created = 0;
        Event::listen($event, function (PmScheduleDate $date) use (&$created): void {
            $created++;
            if ($created === 2) {
                throw new RuntimeException('Injected materialization failure.');
            }
        });

        try {
            app(PmChecksheetService::class)->update(
                $this->serviceRequest($checksheet),
                $checksheet,
                $this->updatePayload($checksheet, $this->wizardPayload($schedule), true),
            );
            $this->fail('Kegagalan materialisasi harus membatalkan transaksi status.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected materialization failure.', $exception->getMessage());
        } finally {
            Event::forget($event);
        }

        $this->assertFalse((bool) $checksheet->fresh()->is_active);
        $this->assertSame(0, PmScheduleDate::query()->where('pm_schedule_id', $schedule->id)->count());
    }

    public function test_deactivate_and_activate_lock_assigned_machines_in_ascending_order(): void
    {
        $checksheet = $this->createChecksheet();
        $first = $this->createSchedule($checksheet, 'MC-STATUS-LOCK-1');
        $second = $this->createSchedule($checksheet, 'MC-STATUS-LOCK-2');
        $sortedIds = [
            (int) $first->checksheetMachine->machine_id,
            (int) $second->checksheetMachine->machine_id,
        ];
        sort($sortedIds, SORT_NUMERIC);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        try {
            app(PmChecksheetService::class)->deactivate($this->serviceRequest($checksheet), $checksheet);
        } finally {
            DB::connection()->disableQueryLog();
        }

        $machineQueries = $this->machineLockQueries();
        $this->assertCount(1, $machineQueries);
        $this->assertSame($sortedIds, array_map('intval', $machineQueries[0]['bindings']));
        $this->assertFalse((bool) $checksheet->fresh()->is_active);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        try {
            app(PmChecksheetService::class)->activate($this->serviceRequest($checksheet), $checksheet);
        } finally {
            DB::connection()->disableQueryLog();
        }

        $machineQueries = $this->machineLockQueries();
        $this->assertCount(1, $machineQueries);
        $this->assertSame($sortedIds, array_map('intval', $machineQueries[0]['bindings']));
        $this->assertTrue((bool) $checksheet->fresh()->is_active);
    }

    public function test_create_locks_selected_machines_in_ascending_order_before_status_write(): void
    {
        $machines = collect(['MC-CREATE-1', 'MC-CREATE-2', 'MC-CREATE-3'])
            ->map(fn (string $code): Machine => Machine::query()->create([
                'location_id' => $this->location->id,
                'machine_code' => $code,
                'machine_name' => $code,
                'qr_token' => strtolower($code),
                'is_active' => true,
            ]))
            ->values()
            ->all();

        $ids = array_map(fn (Machine $machine): int => (int) $machine->id, $machines);
        $sortedIds = $ids;
        sort($sortedIds, SORT_NUMERIC);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        try {
            $checksheet = app(PmChecksheetService::class)->create(
                $this->authenticatedRequest('/pm/master-checksheet', 'POST'),
                [
                    'checksheet_code' => 'PM-CREATE-LOCK',
                    'checksheet_name' => 'Create lock checksheet',
                    'description' => null,
                    'is_active' => true,
                    'selected_machine_ids' => [$ids[2], $ids[0], $ids[1]],
                    'parts' => [],
                    'standards' => [],
                    'schedule' => $this->wizardSchedule(),
                ],
            );
        } finally {
            DB::connection()->disableQueryLog();
        }

        $machineQueries = $this->machineLockQueries();
        $this->assertCount(1, $machineQueries);
        $this->assertSame($sortedIds, array_map('intval', $machineQueries[0]['bindings']));
        $this->assertSame(
            3,
            PmChecksheetMachine::query()->where('pm_checksheet_id', $checksheet->id)->count(),
        );
    }

    private function createChecksheet(string $code = 'PM-SCHEDULE', bool $active = true): PmChecksheet
    {
        return PmChecksheet::query()->create([
            'checksheet_code' => $code,
            'checksheet_name' => $code,
            'is_active' => $active,
        ]);
    }

    private function createSchedule(PmChecksheet $checksheet, string $machineCode): PmSchedule
    {
        $machine = Machine::query()->create([
            'location_id' => $this->location->id,
            'machine_code' => $machineCode,
            'machine_name' => $machineCode,
            'qr_token' => strtolower($machineCode),
            'is_active' => true,
        ]);
        $assignment = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $machine->id,
        ]);

        return PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $assignment->id,
            'frequency_type' => 'weekly',
            'weekly_days' => [5],
            'operational_from' => '2026-08-01',
            'start_date' => '2026-08-01',
            'generate_until' => '2026-09-01',
            'is_active' => true,
        ]);
    }

    private function createScheduleDate(PmSchedule $schedule, string $date, string $status = 'scheduled'): PmScheduleDate
    {
        return PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $schedule->checksheetMachine->machine_id,
            'scheduled_date' => $date,
            'status' => $status,
            'generated_at' => now(),
        ]);
    }

    private function assertScheduleDates(PmSchedule $schedule, array $expectedDates): void
    {
        $this->assertSame($expectedDates, PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->orderBy('scheduled_date')
            ->pluck('scheduled_date')
            ->map(fn ($date): string => $date->toDateString())
            ->all());
    }

    private function serviceRequest(PmChecksheet $checksheet): Request
    {
        return $this->authenticatedRequest('/pm/master-checksheet/'.$checksheet->id, 'PUT');
    }

    private function authenticatedRequest(string $uri, string $method): Request
    {
        $this->actingAsPrime($this->admin);

        $request = Request::create($uri, $method);
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $this->admin);

        return $request;
    }

    /**
     * @return array{selected_machine_ids: list<int>, parts: array<int, list<array<string, mixed>>>, standards: array<string, list<array<string, mixed>>>, schedule: array<string, mixed>}
     */
    private function wizardPayload(PmSchedule $schedule, ?array $selectedMachineIds = null): array
    {
        $machineId = (int) $schedule->checksheetMachine->machine_id;

        return [
            'selected_machine_ids' => $selectedMachineIds ?? [$machineId],
            'parts' => [$machineId => []],
            'standards' => [],
            'schedule' => $this->wizardSchedule(),
        ];
    }

    /**
     * @return array{frequency_type: string, weekly_days: list<int>, monthly_day: null, operational_from: null, start_date: string, generate_until: string}
     */
    private function wizardSchedule(): array
    {
        return [
            'frequency_type' => 'weekly',
            'weekly_days' => [5],
            'monthly_day' => null,
            // Null menahan jendela operasional existing agar fixture
            // 2026-08-01..2026-09-01 tetap deterministik.
            'operational_from' => null,
            'start_date' => '2026-08-01',
            'generate_until' => '2026-09-01',
        ];
    }

    private function updatePayload(PmChecksheet $checksheet, array $wizardPayload, bool $active): array
    {
        return [
            'checksheet_code' => $checksheet->checksheet_code,
            'checksheet_name' => $checksheet->checksheet_name,
            'description' => $checksheet->description,
            'is_active' => $active,
            ...$wizardPayload,
        ];
    }

    /**
     * @return list<array{query: string, bindings: array<int, mixed>, time: float}>
     */
    private function machineLockQueries(): array
    {
        return array_values(array_filter(
            DB::connection()->getQueryLog(),
            static fn (array $query): bool => preg_match('/from\s+[`"]?machines[`"]?/i', $query['query']) === 1
                && preg_match('/order by\s+[`"]?id[`"]?\s+asc/i', $query['query']) === 1,
        ));
    }

    private function expectedDates(): array
    {
        return ['2026-08-07', '2026-08-14', '2026-08-21', '2026-08-28'];
    }
}
