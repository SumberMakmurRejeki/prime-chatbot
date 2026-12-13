<?php

namespace Tests\Feature\Feature\PM;

use App\Models\Location;
use App\Models\Machine;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmChecksheetPart;
use App\Models\PmChecksheetStandard;
use App\Models\PmExecution;
use App\Models\PmExecutionHistory;
use App\Models\PmExecutionItem;
use App\Models\PmExecutionMedia;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use App\Services\PM\PmReviewPresenter;
use App\Services\PM\PmReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Regression kontrak PM Review V2 untuk jalur backend Review.
 *
 * Fokus file ini adalah perilaku service dan endpoint yang menjadi milik
 * Agent A: proyeksi DTO, filter historis, ownership payload contextual,
 * lifecycle, audit approval dan protected delete. Test legacy yang sudah
 * mencakup perilaku lama tidak diduplikasi di sini.
 */
class PmReviewV2Test extends TestCase
{
    use RefreshDatabase;

    protected int $nextExecutionDay = 2;

    protected User $admin;

    protected User $operator;

    protected Machine $machine;

    protected PmExecution $execution;

    protected PmChecksheetPart $part;

    protected PmScheduleDate $scheduleDate;

    protected PmExecutionItem $actionItem;

    protected PmExecutionItem $numberItem;

    protected function setUp(): void
    {
        parent::setUp();
        // Suite V2 ini menguji renderer Inertia; kunci gate secara eksplisit agar tidak bergantung pada .env.
        config(['pm.review_v2_enabled' => true]);
        Storage::fake('public');

        $location = Location::query()->create([
            'location_code' => 'LOC-01',
            'location_name' => 'Line 1',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MC-01',
            'machine_name' => 'Filling Machine A',
            'qr_token' => 'qr-mc-01',
            'is_active' => true,
        ]);

        $this->admin = User::query()->create([
            'name' => 'Admin PRIME',
            'username' => 'admin.v2',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator PRIME',
            'username' => 'operator.v2',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'PM-V2-001',
            'checksheet_name' => 'Checksheet PM V2',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $this->machine->id,
            'assigned_at' => now(),
            'created_by' => $this->admin->id,
        ]);

        $this->part = PmChecksheetPart::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'part_name' => 'Sistem Mekanikal',
            'is_active' => true,
        ]);

        $actionStandard = PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'standard_name' => 'Kondisi Gearbox',
            'input_type' => 'action',
            'action_options' => ['OK', 'LUBRIKASI'],
            'is_required' => true,
            'is_active' => true,
        ]);

        $numberStandard = PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'standard_name' => 'Suhu Bearing',
            'input_type' => 'number',
            'target_value' => 50,
            'unit' => 'C',
            'is_required' => true,
            'is_active' => true,
        ]);

        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addDay()->toDateString(),
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'waiting_review',
        ]);

        $this->execution = PmExecution::query()->create([
            'machine_code_snapshot' => 'MC-01',
            'machine_name_snapshot' => 'Filling Machine A',
            'location_code_snapshot' => 'LOC-01',
            'location_name_snapshot' => 'Line 1',
            'pm_schedule_date_id' => $this->scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'waiting_review',
            'started_at' => now()->subHour(),
            'submitted_at' => now()->subMinutes(20),
        ]);

        $this->actionItem = PmExecutionItem::query()->create([
            'pm_execution_id' => $this->execution->id,
            'pm_checksheet_part_id' => $this->part->id,
            'pm_checksheet_standard_id' => $actionStandard->id,
            'part_name_snapshot' => 'Sistem Mekanikal',
            'standard_name_snapshot' => 'Kondisi Gearbox',
            'input_type_snapshot' => 'action',
            'action_options_snapshot' => ['OK', 'LUBRIKASI'],
            'action_value' => 'OK',
            'is_warning' => false,
            'note' => 'Catatan lama',
        ]);

        $this->numberItem = PmExecutionItem::query()->create([
            'pm_execution_id' => $this->execution->id,
            'pm_checksheet_part_id' => $this->part->id,
            'pm_checksheet_standard_id' => $numberStandard->id,
            'part_name_snapshot' => 'Sistem Mekanikal',
            'standard_name_snapshot' => 'Suhu Bearing',
            'input_type_snapshot' => 'number',
            'target_value_snapshot' => 50,
            'unit_snapshot' => 'C',
            'number_value' => 50,
            'is_warning' => false,
            'note' => 'Catatan lama',
        ]);
    }

    public function test_approval_records_review_note_old_value_from_before_save(): void
    {
        $this->execution->forceFill(['review_note' => 'Catatan lama'])->save();

        app(PmReviewService::class)->approve(
            request: $this->reviewRequest(),
            execution: $this->execution->fresh(),
            admin: $this->admin,
            reviewNote: 'Catatan baru',
            expectedRevision: 0,
        );

        $history = PmExecutionHistory::query()
            ->where('pm_execution_id', $this->execution->id)
            ->where('field_name', 'Review Note')
            ->first();

        $this->assertNotNull($history, 'Perubahan Review Note saat approval harus tercatat di histori.');
        $this->assertSame('Catatan lama', $history->old_value);
        $this->assertSame('Catatan baru', $history->new_value);
        $this->assertSame($this->admin->id, (int) $history->changed_by);
    }

    public function test_update_rejects_foreign_execution_item_and_rolls_back_valid_change(): void
    {
        $foreignItem = $this->createForeignExecutionItem();

        try {
            app(PmReviewService::class)->update(
                request: $this->reviewRequest(),
                execution: $this->execution,
                admin: $this->admin,
                payload: [
                    'items' => [
                        $foreignItem->id => ['action_value' => 'LUBRIKASI'],
                        $this->actionItem->id => ['action_value' => 'LUBRIKASI'],
                    ],
                    'submitted_at' => $this->execution->submitted_at->format('Y-m-d\TH:i'),
                    'change_note' => 'Payload dengan item eksekusi lain',
                ],
                expectedRevision: 0,
            );
            $this->fail('Payload item milik execution lain harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                "items.{$foreignItem->id}",
                $exception->errors(),
                'Error harus menunjuk field item asing yang ditolak.',
            );
        }

        $this->assertSame('OK', $this->actionItem->fresh()->action_value);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
        $this->assertSame(0, PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count());
    }

    public function test_update_rejects_in_progress_execution_without_mutation(): void
    {
        $this->execution->forceFill(['status' => 'in_progress'])->save();
        $this->scheduleDate->forceFill(['status' => 'in_progress'])->save();

        try {
            app(PmReviewService::class)->update(
                request: $this->reviewRequest(),
                execution: $this->execution->fresh(),
                admin: $this->admin,
                payload: [
                    'items' => [$this->actionItem->id => ['action_value' => 'LUBRIKASI']],
                    'submitted_at' => $this->execution->submitted_at->format('Y-m-d\TH:i'),
                    'change_note' => 'Koreksi saat masih in_progress',
                ],
                expectedRevision: 0,
            );
            $this->fail('Execution in_progress masih milik Operator dan tidak boleh diedit Admin.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('execution', $exception->errors());
        }

        $this->assertSame('OK', $this->actionItem->fresh()->action_value);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
        $this->assertSame(0, PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count());
    }

    public function test_update_rejects_contextual_payload_for_legacy_item(): void
    {
        try {
            app(PmReviewService::class)->update(
                request: $this->reviewRequest(),
                execution: $this->execution,
                admin: $this->admin,
                payload: [
                    'execution_contextual' => [
                        $this->actionItem->id => ['condition_action_id' => 501],
                    ],
                    'submitted_at' => $this->execution->submitted_at->format('Y-m-d\TH:i'),
                    'change_note' => 'Payload contextual untuk item legacy',
                ],
                expectedRevision: 0,
            );
            $this->fail('Payload contextual untuk item legacy harus ditolak, bukan diabaikan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey("execution_contextual.{$this->actionItem->id}", $exception->errors());
        }

        $this->assertSame('OK', $this->actionItem->fresh()->action_value);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
        $this->assertSame(0, PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count());
    }

    public function test_existing_v2_execution_uses_review_v2_when_flags_are_off(): void
    {
        $this->execution->forceFill([
            'definition_snapshot_at' => now(),
            'checksheet_id_snapshot' => 9,
        ])->save();
        $mixed = $this->contextualItem($this->execution, ['condition', 'maintenance'], true, 'Mixed Check');

        foreach ([[false, false], [false, true], [true, false], [true, true]] as [$executor, $review]) {
            config(['pm.executor_v2_enabled' => $executor, 'pm.review_v2_enabled' => $review]);
            $this->actingAsPrime($this->admin)
                ->get(route('pm-review.show', $this->execution->id))
                ->assertInertia(fn (Assert $page) => $page->component('PM/Review/Show'));
            $this->actingAsPrime($this->admin)
                ->get(route('pm-review.edit', $this->execution->id))
                ->assertInertia(fn (Assert $page) => $page->component('PM/Review/Edit'));
        }

        config(['pm.executor_v2_enabled' => false, 'pm.review_v2_enabled' => false]);
        $this->inertiaPut(route('pm-review.update', $this->execution->id), [
            'expected_revision' => 0,
            'execution_contextual' => [$mixed->id => [
                'condition_action_id' => 501,
                'maintenance' => ['state' => 'none', 'action_ids' => []],
            ]],
            'change_note' => 'Koreksi saat flag nonaktif',
        ])->assertSessionHasNoErrors()->assertStatus(303);
        $this->assertSame('none', $mixed->fresh()->maintenance_state);
        $this->actingAsPrime($this->admin)
            ->withHeader('X-Inertia', 'true')
            ->patch(route('pm-review.approve', $this->execution->id), [
                'expected_revision' => $this->execution->fresh()->revision,
                'review_note' => 'Disetujui',
            ])->assertSessionHasNoErrors()->assertStatus(303);
        $this->assertSame('approved', $this->execution->fresh()->status);
    }

    public function test_v2_feature_gate_renders_legacy_blade_or_inertia_pages(): void
    {
        config(['pm.review_v2_enabled' => false]);

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.index'))
            ->assertOk()
            ->assertViewIs('pages.pm.review.index');
        $legacyShow = $this->actingAsPrime($this->admin)
            ->get(route('pm-review.show', $this->execution->id))
            ->assertOk()
            ->assertViewIs('pages.pm.review.show');
        $this->assertStringNotContainsString(
            'data-confirm-title="Hapus Data Permanen?"',
            $legacyShow->getContent(),
            'Blade gate-off tidak boleh menampilkan form Delete untuk execution terproteksi.',
        );

        config(['pm.review_v2_enabled' => true]);

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('PM/Review/Index')
                ->has('executions.data')
                ->where('executions.perPage', 10)
                ->has('filters')
                ->has('locations')
                ->has('links.index')
                ->has('auth')
                ->has('manageAi')
                ->has('notificationEndpoints')
                ->has('flash'));

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.show', $this->execution->id))
            ->assertInertia(fn (Assert $page) => $page
                ->component('PM/Review/Show')
                ->has('execution')
                ->has('summary')
                ->has('parts')
                ->has('unassignedMedia')
                ->has('history')
                ->where('actions.deleteUrl', null)
                ->has('flash'));

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.edit', $this->execution->id))
            ->assertInertia(fn (Assert $page) => $page
                ->component('PM/Review/Edit')
                ->has('execution')
                ->has('parts')
                ->has('submittedAtInput')
                ->has('updateUrl')
                ->has('showUrl'));
    }

    public function test_v2_index_filters_and_sorts_complete_historical_identity_before_pagination(): void
    {
        config(['pm.review_v2_enabled' => true]);

        $target = $this->createExecution([
            'machine_code_snapshot' => 'MC-HIST-99',
            'machine_name_snapshot' => 'Old Machine Name',
            'location_code_snapshot' => 'LOC-HIST',
            'location_name_snapshot' => 'Old Location Name',
            'operator_name_snapshot' => 'Hist Operator',
        ]);
        $this->createItem($target, [
            'standard_name_snapshot' => 'Warning Target',
            'is_warning' => true,
        ]);

        // Snapshot parsial tidak boleh ikut pencarian mesin, tetapi operator
        // tetap dapat dicari secara independen.
        $partial = $this->createExecution([
            'machine_code_snapshot' => 'MC-HIST-99',
            'machine_name_snapshot' => 'Old Machine Name',
            'location_code_snapshot' => 'LOC-HIST',
            'location_name_snapshot' => '   ',
            'operator_name_snapshot' => 'Partial Operator',
        ]);

        for ($i = 1; $i <= 11; $i++) {
            $this->createExecution([
                'machine_code_snapshot' => sprintf('MC-FILL-%02d', $i),
                'machine_name_snapshot' => 'Filler Machine '.$i,
                'location_code_snapshot' => $i === 11 ? 'LOC-DELETED' : 'LOC-FILL',
                'location_name_snapshot' => $i === 11 ? 'Deleted Place' : 'Filler Line',
                'operator_name_snapshot' => 'Filler Operator',
            ]);
        }

        $liveLocation = Location::query()->create([
            'location_code' => 'LOC-HIST',
            'location_name' => 'Live Renamed Location',
            'is_active' => true,
        ]);
        Machine::query()->whereKey($this->machine->id)->update([
            'machine_code' => 'MC-LIVE-99',
            'machine_name' => 'Live Renamed Machine',
        ]);
        Location::query()->whereKey($this->machine->location_id)->update([
            'location_name' => 'Live Renamed Line',
        ]);

        $service = app(PmReviewService::class);
        $historical = $service->list(['search' => 'HIST-99'], true);
        $historicalIds = collect($historical['executions']->items())->pluck('id')->all();
        $this->assertContains($target->id, $historicalIds);
        $this->assertNotContains($partial->id, $historicalIds);

        $partialSearch = $service->list(['search' => 'Partial Operator'], true);
        $this->assertContains($partial->id, collect($partialSearch['executions']->items())->pluck('id')->all());

        $oldToken = json_encode(['code' => 'LOC-HIST', 'name' => 'Old Location Name'], JSON_THROW_ON_ERROR);
        $oldPair = $service->list(['location' => $oldToken], true);
        $this->assertSame([$target->id], collect($oldPair['executions']->items())->pluck('id')->all());

        $liveNameToken = json_encode(['code' => 'LOC-HIST', 'name' => 'Live Renamed Location'], JSON_THROW_ON_ERROR);
        $this->assertSame(0, $service->list(['location' => $liveNameToken], true)['executions']->total());

        $this->assertSame(0, $service->list(['location' => '{not-json'], true)['executions']->total());

        $legacyIdFilter = $service->list(['location_id' => $liveLocation->id], true);
        $this->assertSame([$target->id], collect($legacyIdFilter['executions']->items())->pluck('id')->all());

        $options = $service->list([], true)['locations'];
        $historicalOption = collect($options)->firstWhere('name', 'Old Location Name');
        $this->assertNotNull($historicalOption);
        $this->assertSame($liveLocation->id, $historicalOption['legacyId']);
        $deletedOption = collect($options)->firstWhere('name', 'Deleted Place');
        $this->assertNotNull($deletedOption);
        $this->assertNull($deletedOption['legacyId']);

        $sorted = $service->list(['sort' => 'machine_code', 'direction' => 'asc'], true);
        $this->assertSame('MC-01', $sorted['executions']->items()[0]->machine_code_snapshot);

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('PM/Review/Index')
                ->where('executions.total', 14)
                ->where('executions.perPage', 10)
                ->where('executions.lastPage', 2)
                ->has('executions.data', 10)
                ->has('executions.data.0.identity.machineCode')
                ->has('filters.search')
                ->has('filters.location')
                ->has('links.index'));

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.index', ['page' => 2]))
            ->assertInertia(fn (Assert $page) => $page->has('executions.data', 4));
    }

    public function test_v2_show_projects_identity_contextual_results_media_warnings_and_history(): void
    {
        config(['pm.review_v2_enabled' => true]);

        $this->execution->forceFill([
            'definition_snapshot_at' => now(),
            'checksheet_id_snapshot' => 9,
            'checksheet_code_snapshot' => 'PM-V2-001',
            'checksheet_name_snapshot' => 'Checksheet PM V2',
        ])->save();

        Machine::query()->whereKey($this->machine->id)->update([
            'machine_code' => 'MC-LIVE',
            'machine_name' => 'Live Machine Name',
        ]);
        Location::query()->whereKey($this->machine->location_id)->update([
            'location_name' => 'Live Location Name',
        ]);

        $mixed = $this->contextualItem($this->execution, ['condition', 'maintenance'], true, 'Mixed Check');
        $mixed->forceFill(['maintenance_state' => 'performed'])->save();
        $this->contextualResultRow($mixed, 501, 'condition', 'ok', 'SEHAT', 1);
        $this->contextualResultRow($mixed, 601, 'maintenance', null, 'LUBRIKASI', 2);

        $condition = $this->contextualItem($this->execution, ['condition'], true, 'Condition Check');
        $condition->forceFill([
            'is_warning' => true,
            'warning_message' => 'Kondisi mesin NG.',
        ])->save();
        $this->contextualResultRow($condition, 502, 'condition', 'ng', 'RUSAK', 1);

        $maintenance = $this->contextualItem($this->execution, ['maintenance'], true, 'Maintenance Check');
        $maintenance->forceFill(['maintenance_state' => 'none'])->save();

        $multiple = $this->createItem($this->execution, [
            'standard_name_snapshot' => 'Multiple Check',
            'action_options_snapshot' => ['OK', 'LUBRIKASI', 'TAMBAH OLI'],
            'selection_mode_snapshot' => 'multiple',
            'action_value' => null,
        ]);
        $multiple->actionResults()->createMany([
            [
                'selected_label_snapshot' => 'OK',
                'selected_label_identity_hash' => hash('sha256', 'OK'),
                'option_position_snapshot' => 1,
            ],
            [
                'selected_label_snapshot' => 'LUBRIKASI',
                'selected_label_identity_hash' => hash('sha256', 'LUBRIKASI'),
                'option_position_snapshot' => 2,
            ],
        ]);

        $range = $this->createItem($this->execution, [
            'standard_name_snapshot' => 'Range Check',
            'input_type_snapshot' => 'range',
            'min_value_snapshot' => 2,
            'max_value_snapshot' => 5,
            'unit_snapshot' => 'bar',
            'number_value' => 1.8,
            'is_warning' => true,
            'warning_message' => 'Di luar range.',
        ]);

        Storage::disk('public')->put('pm-execution-media/exact.jpg', 'photo');
        $exactMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $this->execution->id,
            'pm_execution_item_id' => $mixed->id,
            'pm_checksheet_part_id' => $this->part->id,
            'part_name_snapshot' => 'Sistem Mekanikal',
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/exact.jpg',
            'file_name' => 'exact.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 100,
        ]);

        Storage::disk('public')->put('pm-execution-media/historical.mp4', 'video');
        PmExecutionMedia::query()->create([
            'pm_execution_id' => $this->execution->id,
            'pm_execution_item_id' => null,
            'pm_checksheet_part_id' => $this->part->id,
            'part_name_snapshot' => 'Sistem Mekanikal',
            'file_type' => 'video',
            'file_path' => 'pm-execution-media/historical.mp4',
            'file_name' => 'historical.mp4',
            'mime_type' => 'video/mp4',
            'file_size' => 200,
        ]);

        Storage::disk('public')->put('pm-execution-media/unassigned.jpg', 'photo');
        PmExecutionMedia::query()->create([
            'pm_execution_id' => $this->execution->id,
            'pm_execution_item_id' => null,
            'pm_checksheet_part_id' => null,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/unassigned.jpg',
            'file_name' => 'unassigned.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 300,
        ]);

        // Media dengan item ID eksekusi lain tidak boleh dipetakan ke Part;
        // baris ini harus muncul sebagai unassigned.
        $foreignItem = $this->createForeignExecutionItem();
        PmExecutionMedia::query()->create([
            'pm_execution_id' => $this->execution->id,
            'pm_execution_item_id' => $foreignItem->id,
            'pm_checksheet_part_id' => $this->part->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/foreign.jpg',
            'file_name' => 'foreign.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 400,
        ]);

        for ($i = 1; $i <= 11; $i++) {
            PmExecutionHistory::query()->create([
                'pm_execution_id' => $this->execution->id,
                'changed_by' => $this->admin->id,
                'changed_at' => now()->subMinutes($i),
                'field_name' => $i <= 2 ? 'Hasil PM [I'.$i.']' : ($i === 3 ? 'Catatan Part' : 'Field '.$i),
                'old_value' => $i === 1
                    ? json_encode(['condition' => 'RUSAK', 'maintenance' => ['state' => 'none', 'actions' => []]], JSON_THROW_ON_ERROR)
                    : (($i === 2 || $i === 3) ? '["OK","LUBRIKASI"]' : 'nilai lama'),
                'new_value' => 'nilai baru',
                'change_note' => 'Alasan '.$i,
                'created_at' => now()->subMinutes($i),
            ]);
        }

        $loaded = app(PmReviewService::class)->findOrFail($this->execution->id);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $props = PmReviewPresenter::show($loaded);
        $this->assertSame([], DB::getQueryLog(), 'Presenter Show tidak boleh menjalankan query.');

        $this->assertSame('MC-01', $props['execution']['identity']['machineCode']);
        $this->assertSame('Filling Machine A', $props['execution']['identity']['machineName']);
        $this->assertSame('Line 1', $props['execution']['identity']['locationName']);
        $this->assertSame('v2', $props['execution']['definitionVersion']);

        $standards = collect($props['parts'])->flatMap(fn (array $part): array => $part['standards']);
        $this->assertSame(7, $props['summary']['standardCount']);
        $this->assertSame(7, $props['summary']['standardsWithResults']);
        $this->assertSame(2, $props['summary']['warningCount']);
        $this->assertSame(3, $props['summary']['photoCount']);
        $this->assertSame(1, $props['summary']['videoCount']);
        $this->assertCount(2, $props['unassignedMedia']);

        $mixedStandard = $standards->firstWhere('id', $mixed->id);
        $this->assertSame('contextual', $mixedStandard['result']['kind']);
        $this->assertSame('v2', $mixedStandard['result']['version']);
        $this->assertSame(501, $mixedStandard['result']['result']['condition_action_id']);
        $this->assertSame('ok', $mixedStandard['result']['result']['condition_semantic_code']);
        $this->assertSame('performed', $mixedStandard['result']['result']['maintenance_state']);
        $this->assertSame([601], $mixedStandard['result']['result']['maintenance_action_ids']);
        $this->assertSame([$exactMedia->id], array_column($mixedStandard['media'], 'id'));

        $conditionStandard = $standards->firstWhere('id', $condition->id);
        $this->assertSame('ng', $conditionStandard['result']['result']['condition_semantic_code']);
        $this->assertTrue($conditionStandard['warning']['active']);

        $maintenanceStandard = $standards->firstWhere('id', $maintenance->id);
        $this->assertSame('none', $maintenanceStandard['result']['result']['maintenance_state']);
        $this->assertSame([], $maintenanceStandard['result']['result']['maintenance_action_ids']);

        $multipleStandard = $standards->firstWhere('id', $multiple->id);
        $this->assertSame('legacyAction', $multipleStandard['result']['kind']);
        $this->assertSame(['OK', 'LUBRIKASI'], $multipleStandard['result']['selected']);
        $this->assertNull($multipleStandard['result']['scalar']);

        $rangeStandard = $standards->firstWhere('id', $range->id);
        $this->assertSame('numeric', $rangeStandard['result']['kind']);
        $this->assertSame('1.80', $rangeStandard['result']['actual']);
        $this->assertSame('2.00', $rangeStandard['result']['min']);
        $this->assertSame('5.00', $rangeStandard['result']['max']);
        $this->assertSame('bar', $rangeStandard['result']['unit']);

        $this->assertCount(1, $props['parts'][0]['historicalMedia']);
        $this->assertSame('historical.mp4', $props['parts'][0]['historicalMedia'][0]['fileName']);
        $this->assertCount(11, $props['history']);
        $this->assertSame('["OK","LUBRIKASI"]', $props['history'][2]['oldDisplay']);
        $this->assertSame('Condition: RUSAK; Tidak ada tindakan', $props['history'][0]['oldDisplay']);
        $this->assertSame('OK, LUBRIKASI', $props['history'][1]['oldDisplay']);
        $this->assertSame('Admin PRIME', $props['history'][0]['actorName']);
        $this->assertNull($props['actions']['deleteUrl']);
        $this->assertNotNull($props['actions']['editUrl']);
        $this->assertNotNull($props['actions']['approveUrl']);

        $partialExecution = $this->createExecution([
            'machine_code_snapshot' => 'MC-PARTIAL',
            'machine_name_snapshot' => 'Partial Machine',
            'location_code_snapshot' => 'LOC-PARTIAL',
            'location_name_snapshot' => null,
        ]);
        $partialProps = PmReviewPresenter::show(app(PmReviewService::class)->findOrFail($partialExecution->id));
        $this->assertNull($partialProps['execution']['identity']);
        $this->assertNull($partialProps['execution']['checksheet']);

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.show', $this->execution->id))
            ->assertInertia(fn (Assert $page) => $page
                ->component('PM/Review/Show')
                ->where('actions.deleteUrl', null)
                ->where('summary.standardCount', 7)
                ->has('parts')
                ->has('history', 11));
    }

    public function test_v2_edit_is_lean_and_only_available_for_waiting_review(): void
    {
        config(['pm.review_v2_enabled' => true]);

        $lean = app(PmReviewService::class)->findForEdit($this->execution->id);
        $this->assertFalse($lean->relationLoaded('media'));
        $this->assertFalse($lean->relationLoaded('history'));
        $this->assertTrue($lean->items->first()->relationLoaded('actionResults'));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $props = PmReviewPresenter::edit($lean);
        $this->assertSame([], DB::getQueryLog(), 'Presenter Edit tidak boleh menjalankan query.');
        $this->assertSame(
            $this->execution->submitted_at->copy()->setTimezone('Asia/Jakarta')->format('Y-m-d\TH:i'),
            $props['submittedAtInput'],
        );
        $this->assertArrayNotHasKey('historicalMedia', $props['parts'][0]);
        $this->assertArrayNotHasKey('media', $props['parts'][0]['standards'][0]);

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.edit', $this->execution->id))
            ->assertInertia(fn (Assert $page) => $page
                ->component('PM/Review/Edit')
                ->missing('parts.0.historicalMedia')
                ->missing('parts.0.standards.0.media'));

        $inProgress = $this->createExecution(['status' => 'in_progress']);
        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.edit', $inProgress->id))
            ->assertRedirect(route('pm-review.show', $inProgress->id))
            ->assertSessionHas('flash_error', 'Hanya hasil PM yang menunggu review yang dapat diedit.');

        $approved = $this->createExecution(['status' => 'approved']);
        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.edit', $approved->id))
            ->assertRedirect(route('pm-review.show', $approved->id))
            ->assertSessionHas('flash_error', 'Hasil PM yang sudah approved tidak dapat diedit lagi.');
    }

    public function test_v2_list_warning_count_matches_detail(): void
    {
        $this->actionItem->forceFill(['is_warning' => true])->save();
        $this->numberItem->forceFill([
            'is_warning' => true,
            'warning_message' => 'Suhu di luar target.',
        ])->save();

        $data = app(PmReviewService::class)->list([], true);
        $row = collect(PmReviewPresenter::index($data, [])['executions']['data'])
            ->firstWhere('id', $this->execution->id);

        $this->assertNotNull($row, 'Execution ber-Warning harus muncul pada daftar Review.');
        $this->assertSame(2, $row['warningCount']);

        $detail = PmReviewPresenter::show(app(PmReviewService::class)->findOrFail($this->execution->id));
        $this->assertSame($detail['summary']['warningCount'], $row['warningCount']);
    }

    public function test_v2_submitted_time_round_trips_in_jakarta_timezone(): void
    {
        config(['pm.review_v2_enabled' => true]);
        $instant = now()->setDateTime(2026, 12, 3, 4, 52, 0);
        $this->execution->forceFill(['submitted_at' => $instant])->save();

        $edit = PmReviewPresenter::edit(
            app(PmReviewService::class)->findForEdit($this->execution->id),
        );
        $this->assertSame('2026-12-03T11:52', $edit['submittedAtInput']);

        // Nilai UI dikonversi browser ke ISO UTC sebelum request mencapai backend.
        $this->inertiaPut(route('pm-review.update', $this->execution->id), [
            'expected_revision' => 0,
            'submitted_at' => '2026-12-03T04:52:00.000Z',
            'change_note' => 'Menyimpan waktu yang sama tanpa pergeseran.',
        ])->assertStatus(303)
            ->assertRedirect(route('pm-review.show', $this->execution->id))
            ->assertSessionHasNoErrors();

        $this->assertTrue($instant->equalTo($this->execution->fresh()->submitted_at));
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
    }

    public function test_v2_put_preserves_absent_fields_and_supports_optional_numeric_and_notes(): void
    {
        config(['pm.review_v2_enabled' => true]);

        $originalSubmittedAt = $this->execution->submitted_at->copy();
        $v2Number = $this->v2NumericItem($this->execution, false, 'Optional Number');
        $this->execution->forceFill(['review_note' => 'Catatan awal'])->save();
        $url = route('pm-review.update', $this->execution->id);

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'items' => [$this->actionItem->id => ['action_value' => 'LUBRIKASI']],
            'change_note' => 'Koreksi tanpa metadata opsional',
        ])->assertStatus(303)
            ->assertRedirect(route('pm-review.show', $this->execution->id))
            ->assertSessionHas('flash_success', 'Koreksi hasil PM selesai.');

        $afterFirst = $this->execution->fresh();
        $this->assertSame(1, (int) $afterFirst->revision);
        $this->assertSame($originalSubmittedAt->format('Y-m-d H:i:s'), $afterFirst->submitted_at->format('Y-m-d H:i:s'));
        $this->assertSame('Catatan awal', $afterFirst->review_note);
        $this->assertSame('LUBRIKASI', $this->actionItem->fresh()->action_value);

        $historyCount = PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count();
        $this->inertiaPut($url, [
            'expected_revision' => 1,
            'items' => [$this->actionItem->id => ['action_value' => 'LUBRIKASI']],
            'change_note' => 'No-op',
        ])->assertStatus(303);
        $this->assertSame(1, (int) $this->execution->fresh()->revision);
        $this->assertSame($historyCount, PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count());

        $this->inertiaPut($url, [
            'expected_revision' => 1,
            'items' => [$v2Number->id => ['number_value' => null]],
            'change_note' => 'Kosongkan numeric optional',
        ])->assertStatus(303);
        $this->assertNull($v2Number->fresh()->number_value);
        $this->assertSame(2, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 2,
            'items' => [$this->numberItem->id => ['number_value' => null]],
            'change_note' => 'Required tidak boleh kosong',
        ])->assertStatus(303)
            ->assertSessionHasErrors("items.{$this->numberItem->id}.number_value");
        $this->assertSame('50.00', $this->numberItem->fresh()->number_value);
        $this->assertSame(2, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 2,
            'standard_notes' => [$v2Number->id => 'Catatan Standard baru'],
            'change_note' => 'Isi catatan standard',
        ])->assertStatus(303);
        $this->assertSame('Catatan Standard baru', $v2Number->fresh()->standard_note);
        $this->assertSame(3, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 3,
            'standard_notes' => [$v2Number->id => ''],
            'change_note' => 'Hapus catatan standard',
        ])->assertStatus(303);
        $this->assertNull($v2Number->fresh()->standard_note);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $this->execution->id,
            'field_name' => "Catatan Standard [I{$v2Number->id}]",
            'new_value' => null,
        ]);

        $this->inertiaPut($url, [
            'expected_revision' => 4,
            'items' => [$this->actionItem->id => ['action_value' => 'OK']],
            'review_note' => '',
            'change_note' => 'Hapus review note',
        ])->assertStatus(303);
        $this->assertNull($this->execution->fresh()->review_note);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $this->execution->id,
            'field_name' => 'Review Note',
            'old_value' => 'Catatan awal',
            'new_value' => null,
        ]);

        $this->execution->forceFill(['review_note' => 'Tetap tersimpan'])->save();
        $this->inertiaPut($url, [
            'expected_revision' => 5,
            'items' => [$this->actionItem->id => ['action_value' => 'LUBRIKASI']],
            'change_note' => 'Tanpa review_note',
        ])->assertStatus(303);
        $this->assertSame('Tetap tersimpan', $this->execution->fresh()->review_note);

        $this->inertiaPut($url, [
            'expected_revision' => 6,
            'submitted_at' => '',
            'change_note' => 'Tanggal submit blank',
        ])->assertStatus(303)
            ->assertSessionHasErrors('submitted_at');
    }

    public function test_v2_put_contextual_condition_maintenance_mixed_and_none(): void
    {
        config(['pm.review_v2_enabled' => true]);

        $condition = $this->contextualItem($this->execution, ['condition'], true, 'Condition Only');
        $maintenance = $this->contextualItem($this->execution, ['maintenance'], true, 'Maintenance Only');
        $mixed = $this->contextualItem($this->execution, ['condition', 'maintenance'], true, 'Mixed Required');
        $optionalMixed = $this->contextualItem($this->execution, ['condition', 'maintenance'], false, 'Mixed Optional');
        $url = route('pm-review.update', $this->execution->id);

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'execution_contextual' => [$condition->id => ['condition_action_id' => 502]],
            'change_note' => 'Condition NG',
        ])->assertStatus(303);
        $this->assertTrue($condition->fresh()->is_warning);
        $this->assertSame(1, $condition->actionResults()->where('action_category_snapshot', 'condition')->count());
        $this->assertSame(1, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 1,
            'execution_contextual' => [
                $maintenance->id => ['maintenance' => ['state' => 'performed', 'action_ids' => [601]]],
            ],
            'change_note' => 'Maintenance performed',
        ])->assertStatus(303);
        $this->assertSame('performed', $maintenance->fresh()->maintenance_state);
        $this->assertSame(2, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 2,
            'execution_contextual' => [
                $maintenance->id => ['maintenance' => ['state' => 'none', 'action_ids' => []]],
            ],
            'change_note' => 'Maintenance none',
        ])->assertStatus(303);
        $this->assertSame('none', $maintenance->fresh()->maintenance_state);
        $this->assertSame(3, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 3,
            'execution_contextual' => [$mixed->id => [
                'condition_action_id' => 501,
                'maintenance' => ['state' => 'none', 'action_ids' => []],
            ]],
            'change_note' => 'Mixed none',
        ])->assertStatus(303);
        $this->assertSame('none', $mixed->fresh()->maintenance_state);
        $this->assertSame(4, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 4,
            'execution_contextual' => [$mixed->id => [
                'maintenance' => ['state' => 'performed', 'action_ids' => [601]],
            ]],
            'change_note' => 'Mixed performed',
        ])->assertStatus(303);
        $this->assertSame('performed', $mixed->fresh()->maintenance_state);
        $this->assertSame(1, $mixed->actionResults()->where('action_category_snapshot', 'maintenance')->count());
        $this->assertSame(5, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 5,
            'execution_contextual' => [$mixed->id => [
                'maintenance' => ['state' => 'none', 'action_ids' => []],
            ]],
            'change_note' => 'Mixed none kembali',
        ])->assertStatus(303);
        $this->assertSame('none', $mixed->fresh()->maintenance_state);
        $this->assertSame(0, $mixed->actionResults()->where('action_category_snapshot', 'maintenance')->count());
        $this->assertSame(6, (int) $this->execution->fresh()->revision);

        $historyCount = PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count();
        $this->inertiaPut($url, [
            'expected_revision' => 6,
            'execution_contextual' => [$mixed->id => [
                'maintenance' => ['state' => 'none', 'action_ids' => []],
            ]],
            'change_note' => 'No-op',
        ])->assertStatus(303);
        $this->assertSame(6, (int) $this->execution->fresh()->revision);
        $this->assertSame($historyCount, PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count());

        $this->inertiaPut($url, [
            'expected_revision' => 6,
            'execution_contextual' => [$mixed->id => []],
            'change_note' => 'Maintenance absent',
        ])->assertStatus(303);
        $this->assertSame('none', $mixed->fresh()->maintenance_state);
        $this->assertSame(6, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 6,
            'execution_contextual' => [$mixed->id => ['maintenance' => ['state' => 'performed', 'action_ids' => [601]]]],
            'change_note' => 'Maintenance performed before absent patch',
        ])->assertStatus(303);
        $this->assertSame(7, (int) $this->execution->fresh()->revision);
        $this->inertiaPut($url, [
            'expected_revision' => 7,
            'execution_contextual' => [$mixed->id => []],
            'change_note' => 'Maintenance absent preserves performed',
        ])->assertStatus(303);
        $this->assertSame('performed', $mixed->fresh()->maintenance_state);
        $this->assertSame(7, (int) $this->execution->fresh()->revision);

        $this->inertiaPut($url, [
            'expected_revision' => 7,
            'execution_contextual' => [$optionalMixed->id => []],
            'change_note' => 'Optional mixed unanswered',
        ])->assertStatus(303);
        $this->assertSame(0, $optionalMixed->actionResults()->count());
        $this->assertSame(7, (int) $this->execution->fresh()->revision);
    }

    public function test_v2_put_condition_only_preserves_unanswered_mixed_maintenance(): void
    {
        config(['pm.review_v2_enabled' => true]);
        $mixed = $this->contextualItem($this->execution, ['condition', 'maintenance'], false, 'Mixed Unanswered');
        $this->assertNull($mixed->maintenance_state);
        $this->assertSame(0, $mixed->actionResults()->count());

        $this->inertiaPut(route('pm-review.update', $this->execution->id), [
            'expected_revision' => 0,
            'execution_contextual' => [$mixed->id => ['condition_action_id' => 501]],
            'change_note' => 'Condition-only Review',
        ])->assertStatus(303);

        $this->assertNull($mixed->fresh()->maintenance_state);
        $this->assertSame(1, $mixed->actionResults()->where('action_category_snapshot', 'condition')->count());
        $this->assertSame(1, (int) $this->execution->fresh()->revision);
    }

    public function test_v2_put_inertia_reports_stale_foreign_and_cross_type_errors_without_mutation(): void
    {
        config(['pm.review_v2_enabled' => true]);

        $foreignItem = $this->createForeignExecutionItem();
        $contextual = $this->contextualItem($this->execution, ['condition'], true, 'Context Check');
        $url = route('pm-review.update', $this->execution->id);

        $this->inertiaPut($url, [
            'expected_revision' => 99,
            'items' => [$this->actionItem->id => ['action_value' => 'LUBRIKASI']],
            'change_note' => 'Stale revision',
        ])->assertStatus(303)
            ->assertSessionHas('flash_error', 'Data PM ini telah berubah sejak halaman dibuka. Data terbaru tidak ditimpa. Silakan muat ulang untuk melihat perubahan terbaru.')
            ->assertSessionHasErrors('expected_revision');
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
        $this->assertSame('OK', $this->actionItem->fresh()->action_value);

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'items' => [
                $foreignItem->id => ['action_value' => 'LUBRIKASI'],
                $this->actionItem->id => ['action_value' => 'LUBRIKASI'],
            ],
            'change_note' => 'Foreign item',
        ])->assertStatus(303)
            ->assertSessionHasErrors("items.{$foreignItem->id}");
        $this->assertSame('OK', $this->actionItem->fresh()->action_value);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
        $this->assertSame(0, PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count());

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'items' => [$contextual->id => ['action_value' => 'SEHAT']],
            'change_note' => 'Legacy payload untuk contextual',
        ])->assertStatus(303)
            ->assertSessionHasErrors("items.{$contextual->id}");
        $this->assertSame(0, $contextual->actionResults()->count());

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'execution_contextual' => [$this->actionItem->id => ['condition_action_id' => 501]],
            'change_note' => 'Contextual payload untuk legacy',
        ])->assertStatus(303)
            ->assertSessionHasErrors("execution_contextual.{$this->actionItem->id}");

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'items' => [
                $this->actionItem->id => [
                    'action_value' => 'LUBRIKASI',
                    'number_value' => '99',
                ],
            ],
            'change_note' => 'Action item dengan number_value',
        ])->assertStatus(303)
            ->assertSessionHasErrors("items.{$this->actionItem->id}.number_value");
        $this->assertSame('OK', $this->actionItem->fresh()->action_value);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
        $this->assertSame(0, PmExecutionHistory::query()->where('pm_execution_id', $this->execution->id)->count());

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'items' => [
                $this->numberItem->id => [
                    'number_value' => '45',
                    'snapshot' => ['tampered' => true],
                ],
            ],
            'change_note' => 'Field snapshot terlarang',
        ])->assertStatus(303)
            ->assertSessionHasErrors("items.{$this->numberItem->id}");
        $this->assertSame('50.00', $this->numberItem->fresh()->number_value);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
    }

    public function test_v2_approval_records_note_before_save_and_warning_does_not_block(): void
    {
        config(['pm.review_v2_enabled' => true]);

        $this->execution->forceFill(['review_note' => 'Catatan lama'])->save();
        $this->numberItem->forceFill([
            'is_warning' => true,
            'warning_message' => 'Warning tidak memblokir approval.',
        ])->save();

        $this->actingAsPrime($this->admin)
            ->withHeader('X-Inertia', 'true')
            ->patch(route('pm-review.approve', $this->execution->id), [
                'expected_revision' => 0,
                'review_note' => 'Catatan baru',
            ])
            ->assertStatus(303)
            ->assertRedirect(route('pm-review.show', $this->execution->id));

        $approved = $this->execution->fresh();
        $this->assertSame('approved', $approved->status);
        $this->assertSame('Catatan baru', $approved->review_note);
        $this->assertSame($this->admin->id, (int) $approved->approved_by);

        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $this->execution->id,
            'field_name' => 'Review Note',
            'old_value' => 'Catatan lama',
            'new_value' => 'Catatan baru',
            'changed_by' => $this->admin->id,
            'change_note' => 'Catatan baru',
        ]);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $this->execution->id,
            'field_name' => 'Status PM',
            'old_value' => 'waiting_review',
            'new_value' => 'approved',
        ]);
    }

    public function test_approval_preserves_an_omitted_review_note_and_audits_explicit_clear(): void
    {
        $oldNote = '  Catatan historis  ';
        $this->execution->forceFill(['review_note' => $oldNote])->save();
        $editedExecution = $this->createExecution(['review_note' => $oldNote]);

        $this->actingAsPrime($this->admin)
            ->patch(route('pm-review.approve', $this->execution->id), ['expected_revision' => 0])
            ->assertRedirect(route('pm-review.show', $this->execution->id));
        $this->assertSame($oldNote, $this->execution->fresh()->review_note);
        $this->assertDatabaseMissing('pm_execution_history', [
            'pm_execution_id' => $this->execution->id,
            'field_name' => 'Review Note',
        ]);

        $this->patch(route('pm-review.approve', $editedExecution->id), [
            'expected_revision' => 0,
            'review_note' => '',
        ])->assertRedirect(route('pm-review.show', $editedExecution->id));
        $this->assertNull($editedExecution->fresh()->review_note);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $editedExecution->id,
            'field_name' => 'Review Note',
            'old_value' => $oldNote,
            'new_value' => null,
            'changed_by' => $this->admin->id,
            'change_note' => 'Disetujui Admin.',
        ]);
    }

    public function test_v2_put_part_notes_updates_items_and_audits_change(): void
    {
        config(['pm.review_v2_enabled' => true]);
        $url = route('pm-review.update', $this->execution->id);

        // Dua item pada Part yang sama berbagi satu catatan; field absen
        // untuk item lain tidak boleh mengubah hasilnya.
        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'part_notes' => [$this->part->id => 'Catatan Part baru'],
            'change_note' => 'Menambah catatan Part.',
        ])->assertStatus(303)
            ->assertRedirect(route('pm-review.show', $this->execution->id))
            ->assertSessionHasNoErrors();

        $this->assertSame('Catatan Part baru', $this->actionItem->fresh()->note);
        $this->assertSame('Catatan Part baru', $this->numberItem->fresh()->note);
        $this->assertSame(1, (int) $this->execution->fresh()->revision);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $this->execution->id,
            'field_name' => 'Catatan Part: Sistem Mekanikal',
            'old_value' => 'Catatan lama',
            'new_value' => 'Catatan Part baru',
            'change_note' => 'Menambah catatan Part.',
        ]);

        $this->inertiaPut($url, [
            'expected_revision' => 1,
            'part_notes' => [$this->part->id => '   '],
            'change_note' => 'Menghapus catatan Part.',
        ])->assertStatus(303)
            ->assertSessionHasNoErrors();

        $this->assertNull($this->actionItem->fresh()->note);
        $this->assertNull($this->numberItem->fresh()->note);
        $this->assertSame(2, (int) $this->execution->fresh()->revision);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $this->execution->id,
            'field_name' => 'Catatan Part: Sistem Mekanikal',
            'old_value' => 'Catatan Part baru',
            'new_value' => null,
        ]);

        // Payload tanpa part_notes mempertahankan nilai tersimpan.
        $this->inertiaPut($url, [
            'expected_revision' => 2,
            'items' => [$this->actionItem->id => ['action_value' => 'LUBRIKASI']],
            'change_note' => 'Tanpa catatan Part.',
        ])->assertStatus(303);
        $this->assertNull($this->actionItem->fresh()->note);
        $this->assertSame(3, (int) $this->execution->fresh()->revision);
    }

    /**
     * Regresi koreksi A (P0) di jalur Review: Part note pada Part yang seluruh
     * itemnya contextual V2 harus ditolak read-only dan tidak mengubah apa pun.
     */
    public function test_v2_put_part_notes_rejects_frozen_contextual_part_as_read_only(): void
    {
        // Seluruh item Part dibekukan contextual V2: guard read-only berlaku.
        foreach ([$this->actionItem, $this->numberItem] as $index => $item) {
            $item->forceFill([
                'selection_mode_snapshot' => 'contextual',
                'definition_context_snapshot' => ['version' => 'v2'],
                'note' => $index === 0 ? 'Catatan historis' : 'Catatan lama kedua',
            ])->save();
        }
        $url = route('pm-review.update', $this->execution->id);

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'part_notes' => [$this->part->id => 'Catatan Part baru'],
            'change_note' => 'Mencoba mengubah catatan Part contextual.',
        ])->assertSessionHasErrors("part_notes.{$this->part->id}");

        $this->assertSame('Catatan historis', $this->actionItem->fresh()->note);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
    }

    /**
     * Regresi koreksi A: Part campuran masih melanggar kontrak read-only
     * karena Part note bersifat shared value untuk seluruh item Part.
     */
    public function test_v2_put_part_notes_rejects_mixed_part_containing_contextual_item(): void
    {
        $contextualItem = $this->contextualItem(
            $this->execution,
            ['condition'],
            true,
            'Kondisi Contextual',
        );

        $this->actionItem->forceFill(['note' => 'Catatan legacy A'])->save();
        $this->numberItem->forceFill(['note' => 'Catatan legacy B'])->save();
        $contextualItem->forceFill(['note' => 'Catatan historis'])->save();

        $historyCount = DB::table('pm_execution_history')
            ->where('pm_execution_id', $this->execution->id)
            ->count();
        $url = route('pm-review.update', $this->execution->id);

        $this->inertiaPut($url, [
            'expected_revision' => 0,
            'part_notes' => [$this->part->id => 'Catatan baru'],
            'change_note' => 'Koreksi catatan.',
        ])->assertStatus(303)
            ->assertSessionHasErrors("part_notes.{$this->part->id}");

        $this->assertSame('Catatan legacy A', $this->actionItem->fresh()->note);
        $this->assertSame('Catatan legacy B', $this->numberItem->fresh()->note);
        $this->assertSame('Catatan historis', $contextualItem->fresh()->note);
        $this->assertSame(0, (int) $this->execution->fresh()->revision);
        $this->assertSame(
            $historyCount,
            DB::table('pm_execution_history')
                ->where('pm_execution_id', $this->execution->id)
                ->count(),
        );
    }

    public function test_v2_put_numeric_reevaluates_warning_from_snapshot(): void
    {
        config(['pm.review_v2_enabled' => true]);
        $this->numberItem->forceFill(['is_warning' => false, 'warning_message' => null])->save();

        $this->inertiaPut(route('pm-review.update', $this->execution->id), [
            'expected_revision' => 0,
            'items' => [$this->numberItem->id => ['number_value' => '99']],
            'change_note' => 'Koreksi di luar target.',
        ])->assertStatus(303)
            ->assertSessionHasNoErrors();

        $outOfRange = $this->numberItem->fresh();
        $this->assertSame('99.00', $outOfRange->number_value);
        $this->assertTrue($outOfRange->is_warning);
        $this->assertStringContainsString('tidak sesuai target', (string) $outOfRange->warning_message);

        $this->inertiaPut(route('pm-review.update', $this->execution->id), [
            'expected_revision' => 1,
            'items' => [$this->numberItem->id => ['number_value' => '50']],
            'change_note' => 'Koreksi ke target.',
        ])->assertStatus(303)
            ->assertSessionHasNoErrors();

        $inRange = $this->numberItem->fresh();
        $this->assertSame('50.00', $inRange->number_value);
        $this->assertFalse($inRange->is_warning);
        $this->assertNull($inRange->warning_message);

        // Optional numeric V2 yang dikosongkan juga menghapus warning.
        $optional = $this->v2NumericItem($this->execution, false, 'Optional Warning');
        $optional->forceFill(['number_value' => 99, 'is_warning' => true, 'warning_message' => 'Di luar target.'])->save();
        $optional->refresh();
        $this->inertiaPut(route('pm-review.update', $this->execution->id), [
            'expected_revision' => 2,
            'items' => [$optional->id => ['number_value' => null]],
            'change_note' => 'Kosongkan hasil optional.',
        ])->assertStatus(303)
            ->assertSessionHasNoErrors();

        $cleared = $optional->fresh();
        $this->assertNull($cleared->number_value);
        $this->assertFalse($cleared->is_warning);
        $this->assertNull($cleared->warning_message);
    }

    /**
     * @param  array<int, string>  $categories
     */
    private function contextualItem(
        PmExecution $execution,
        array $categories,
        bool $required,
        string $name,
    ): PmExecutionItem {
        $actions = [];
        $position = 1;
        if (in_array('condition', $categories, true)) {
            $actions[] = ['action_id' => 501, 'label' => 'SEHAT', 'category' => 'condition', 'semantic_code' => 'ok', 'position' => $position++];
            $actions[] = ['action_id' => 502, 'label' => 'RUSAK', 'category' => 'condition', 'semantic_code' => 'ng', 'position' => $position++];
        }
        if (in_array('maintenance', $categories, true)) {
            $actions[] = ['action_id' => 601, 'label' => 'LUBRIKASI', 'category' => 'maintenance', 'semantic_code' => null, 'position' => $position++];
            $actions[] = ['action_id' => 602, 'label' => 'REPAIR', 'category' => 'maintenance', 'semantic_code' => null, 'position' => $position++];
        }

        return $this->createItem($execution, [
            'standard_name_snapshot' => $name,
            'input_type_snapshot' => 'action',
            'selection_mode_snapshot' => 'contextual',
            'action_options_snapshot' => null,
            'action_value' => null,
            'is_required_snapshot' => $required,
            'definition_context_snapshot' => [
                'version' => 'v2',
                'part' => [
                    'id' => $this->part->id,
                    'name' => 'Sistem Mekanikal',
                    'description' => 'Bagian mekanikal',
                ],
                'standard' => [
                    'id' => null,
                    'name' => $name,
                    'description' => 'Deskripsi '.$name,
                ],
                'checksheet' => [
                    'id' => null,
                    'code' => 'PM-V2-001',
                    'name' => 'Checksheet PM V2',
                ],
                'actions' => $actions,
            ],
        ]);
    }

    private function contextualResultRow(
        PmExecutionItem $item,
        int $actionId,
        string $category,
        ?string $semantic,
        string $label,
        int $position,
    ): void {
        $item->actionResults()->create([
            'selected_label_snapshot' => $label,
            'selected_label_identity_hash' => hash('sha256', $category.'|'.$label),
            'option_position_snapshot' => $position,
            'action_id_snapshot' => $actionId,
            'action_category_snapshot' => $category,
            'condition_semantic_snapshot' => $semantic,
        ]);
    }

    private function v2NumericItem(PmExecution $execution, bool $required, string $name): PmExecutionItem
    {
        return $this->createItem($execution, [
            'standard_name_snapshot' => $name,
            'input_type_snapshot' => 'number',
            'selection_mode_snapshot' => null,
            'is_required_snapshot' => $required,
            'target_value_snapshot' => 10,
            'number_value' => 12.3,
            'definition_context_snapshot' => [
                'version' => 'v2',
                'part' => ['id' => $this->part->id, 'name' => 'Sistem Mekanikal', 'description' => null],
                'standard' => ['id' => null, 'name' => $name, 'description' => null],
                'actions' => [],
            ],
        ]);
    }

    private function createExecution(array $overrides = []): PmExecution
    {
        $this->nextExecutionDay++;
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $this->scheduleDate->pm_schedule_id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->addDays($this->nextExecutionDay)->toDateString(),
            'status' => 'waiting_review',
        ]);

        return PmExecution::query()->create(array_merge([
            'machine_code_snapshot' => 'MC-01',
            'machine_name_snapshot' => 'Filling Machine A',
            'location_code_snapshot' => 'LOC-01',
            'location_name_snapshot' => 'Line 1',
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'waiting_review',
            'started_at' => now()->subHour(),
            'submitted_at' => now()->subMinutes(20),
        ], $overrides));
    }

    private function createItem(PmExecution $execution, array $overrides = []): PmExecutionItem
    {
        return PmExecutionItem::query()->create(array_merge([
            'pm_execution_id' => $execution->id,
            'pm_checksheet_part_id' => $this->part->id,
            'pm_checksheet_standard_id' => null,
            'part_name_snapshot' => 'Sistem Mekanikal',
            'standard_name_snapshot' => 'Standard Tambahan',
            'input_type_snapshot' => 'action',
            'action_options_snapshot' => ['OK', 'LUBRIKASI'],
            'action_value' => 'OK',
            'is_warning' => false,
        ], $overrides));
    }

    private function inertiaPut(string $url, array $payload): TestResponse
    {
        return $this->actingAsPrime($this->admin)
            ->withHeader('X-Inertia', 'true')
            ->put($url, $payload);
    }

    private function createForeignExecutionItem(): PmExecutionItem
    {
        $foreignScheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $this->scheduleDate->pm_schedule_id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->addDay()->toDateString(),
            'status' => 'waiting_review',
        ]);

        $foreignExecution = PmExecution::query()->create([
            'machine_code_snapshot' => 'MC-01',
            'machine_name_snapshot' => 'Filling Machine A',
            'location_code_snapshot' => 'LOC-01',
            'location_name_snapshot' => 'Line 1',
            'pm_schedule_date_id' => $foreignScheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'waiting_review',
            'started_at' => now()->subHour(),
            'submitted_at' => now()->subMinutes(20),
        ]);

        return PmExecutionItem::query()->create([
            'pm_execution_id' => $foreignExecution->id,
            'pm_checksheet_part_id' => $this->part->id,
            'pm_checksheet_standard_id' => $this->actionItem->pm_checksheet_standard_id,
            'part_name_snapshot' => 'Sistem Mekanikal',
            'standard_name_snapshot' => 'Kondisi Gearbox',
            'input_type_snapshot' => 'action',
            'action_options_snapshot' => ['OK', 'LUBRIKASI'],
            'action_value' => 'OK',
            'is_warning' => false,
        ]);
    }

    private function reviewRequest(): Request
    {
        $request = Request::create('/', 'GET');
        $request->setLaravelSession(app('session.store'));

        return $request;
    }
}
