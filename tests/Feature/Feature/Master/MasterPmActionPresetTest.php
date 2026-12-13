<?php

namespace Tests\Feature\Feature\Master;

use App\Models\Location;
use App\Models\Machine;
use App\Models\PmAction;
use App\Models\PmActionPreset;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmChecksheetPart;
use App\Models\PmChecksheetStandard;
use App\Models\PmExecution;
use App\Models\PmExecutionItem;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use App\Services\Auth\ActivityLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MasterPmActionPresetTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected PmChecksheetStandard $standard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create(['name' => 'Admin PRIME', 'username' => 'admin.preset', 'password' => Hash::make('password'), 'role' => 'admin', 'is_active' => true]);
        $this->operator = User::query()->create(['name' => 'Operator PRIME', 'username' => 'operator.preset', 'password' => Hash::make('password'), 'role' => 'operator', 'is_active' => true]);

        $location = Location::query()->create(['location_code' => 'LOC-PRESET', 'location_name' => 'Line Preset', 'is_active' => true]);
        $machine = Machine::query()->create(['location_id' => $location->id, 'machine_code' => 'MC-PRESET', 'machine_name' => 'Preset Machine', 'qr_token' => 'qr-preset', 'is_active' => true]);
        $checksheet = PmChecksheet::query()->create(['checksheet_code' => 'PM-PRESET', 'checksheet_name' => 'Preset Checksheet', 'is_active' => true, 'created_by' => $this->admin->id]);
        $assignment = PmChecksheetMachine::query()->create(['pm_checksheet_id' => $checksheet->id, 'machine_id' => $machine->id, 'created_by' => $this->admin->id]);
        $part = PmChecksheetPart::query()->create(['pm_checksheet_machine_id' => $assignment->id, 'part_name' => 'Part Preset', 'is_active' => true]);
        $this->standard = PmChecksheetStandard::query()->create(['pm_checksheet_part_id' => $part->id, 'standard_name' => 'Standard Preset', 'input_type' => 'action', 'action_options' => ['OK', 'NG'], 'is_required' => true, 'is_active' => true]);
    }

    /** @return array{ok:PmAction,ng:PmAction,extra:PmAction,maintenance:PmAction} */
    private function actions(): array
    {
        return [
            'ok' => PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION]),
            'ng' => PmAction::query()->create(['action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION]),
            'extra' => PmAction::query()->create(['action_label' => 'RUSAK', 'category' => PmAction::CATEGORY_CONDITION]),
            'maintenance' => PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]),
        ];
    }

    /** @param array{ok:PmAction,ng:PmAction,extra:PmAction,maintenance:PmAction} $actions */
    private function payload(array $actions): array
    {
        return [
            ['id' => $actions['ok']->id, 'semantic_code' => 'ok'],
            ['id' => $actions['ng']->id, 'semantic_code' => 'ng'],
            ['id' => $actions['maintenance']->id, 'semantic_code' => null],
        ];
    }

    public function test_admin_can_create_ordered_preset_and_existing_standard_is_unchanged(): void
    {
        $actions = $this->actions();
        $this->standard->actions()->sync([$actions['ok']->id => ['position' => 1]]);
        $beforeOptions = $this->standard->getRawOriginal('action_options');
        $beforePivot = $this->standard->actions()->pluck('pm_actions.id')->all();

        $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Maintenance Umum', 'actions' => $this->payload($actions)])->assertRedirect()->assertSessionHasNoErrors();

        $preset = PmActionPreset::query()->firstOrFail();
        $this->assertSame([$actions['ok']->id, $actions['ng']->id, $actions['maintenance']->id], $preset->actions->pluck('id')->all());
        $this->assertSame(['ok', 'ng', null], $preset->actions->map(fn ($action) => $action->pivot->semantic_code)->all());
        $this->assertSame($beforeOptions, $this->standard->fresh()->getRawOriginal('action_options'));
        $this->assertSame($beforePivot, $this->standard->fresh()->actions()->pluck('pm_actions.id')->all());
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'master_action_preset', 'action' => 'create', 'record_id' => $preset->id]);
    }

    public function test_preset_allows_multiple_conditions_with_repeated_ng_and_contextual_assessments(): void
    {
        $actions = $this->actions();
        $members = [
            ['id' => $actions['ok']->id, 'semantic_code' => 'ok'],
            ['id' => $actions['ng']->id, 'semantic_code' => 'ng'],
            ['id' => $actions['extra']->id, 'semantic_code' => 'ng'],
        ];

        $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'NORMAL AUS RUSAK', 'actions' => $members])->assertRedirect()->assertSessionHasNoErrors();
        $first = PmActionPreset::query()->firstOrFail();
        $second = PmActionPreset::query()->create(['preset_name' => 'Konteks kedua']);
        $second->actions()->sync([$actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ng'], $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ok']]);

        $this->assertSame(['ok', 'ng', 'ng'], $first->fresh()->actions->map(fn ($action) => $action->pivot->semantic_code)->all());
        $this->assertSame('ng', $second->fresh()->actions()->whereKey($actions['ok']->id)->firstOrFail()->pivot->semantic_code);
        $this->assertSame('ok', $first->fresh()->actions()->whereKey($actions['ok']->id)->firstOrFail()->pivot->semantic_code);
    }

    public function test_admin_can_create_condition_only_preset(): void
    {
        $actions = $this->actions();
        $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', [
            'preset_name' => 'Pengecekan Kondisi',
            'actions' => [['id' => $actions['ok']->id, 'semantic_code' => 'ok'], ['id' => $actions['ng']->id, 'semantic_code' => 'ng']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([$actions['ok']->id, $actions['ng']->id], PmActionPreset::query()->firstOrFail()->actions->pluck('id')->all());
    }

    public function test_preset_index_returns_condition_maintenance_and_mixed_presets(): void
    {
        $actions = $this->actions();
        $condition = PmActionPreset::query()->create(['preset_name' => 'Kondisi', 'is_active' => true]);
        $condition->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);
        $maintenance = PmActionPreset::query()->create(['preset_name' => 'Maintenance', 'is_active' => true]);
        $maintenance->actions()->sync([
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 1, 'semantic_code' => null],
        ]);
        $mixed = PmActionPreset::query()->create(['preset_name' => 'Campuran', 'is_active' => true]);
        $mixed->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 2, 'semantic_code' => null],
            $actions['ng']->id => ['category' => 'condition', 'position' => 3, 'semantic_code' => 'ng'],
        ]);
        $inactive = PmActionPreset::query()->create(['preset_name' => 'Nonaktif', 'is_active' => false]);
        $inactive->actions()->sync([
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 1, 'semantic_code' => null],
        ]);

        $this->actingAsPrime($this->admin)
            ->getJson(route('master-checksheet.action-presets.index'))
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.preset_name', 'Campuran')
            ->assertJsonPath('data.0.actions.0.semantic_code', 'ok')
            ->assertJsonPath('data.0.actions.1.semantic_code', null)
            ->assertJsonPath('data.0.actions.2.semantic_code', 'ng')
            ->assertJsonPath('data.1.preset_name', 'Kondisi')
            ->assertJsonPath('data.2.preset_name', 'Maintenance')
            ->assertJsonPath('data.2.actions.0.category', 'maintenance')
            ->assertJsonPath('data.2.actions.0.semantic_code', null)
            ->assertJsonPath('data.3.is_active', false);

        $this->actingAsPrime($this->admin)
            ->getJson(route('master-checksheet.action-presets.index', ['condition_only' => 1]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.preset_name', 'Kondisi');
    }

    public function test_preset_creation_does_not_change_existing_execution_snapshot(): void
    {
        $actions = $this->actions();
        $checksheetMachine = $this->standard->part->checksheetMachine;
        $schedule = PmSchedule::query()->create(['pm_checksheet_machine_id' => $checksheetMachine->id, 'frequency_type' => 'daily', 'start_date' => '2026-11-26', 'generate_until' => '2026-11-26', 'is_active' => true, 'created_by' => $this->admin->id]);
        $scheduleDate = PmScheduleDate::query()->create(['pm_schedule_id' => $schedule->id, 'machine_id' => $checksheetMachine->machine_id, 'scheduled_date' => '2026-11-26', 'status' => 'in_progress']);
        $execution = PmExecution::query()->create(['pm_schedule_date_id' => $scheduleDate->id, 'machine_id' => $checksheetMachine->machine_id, 'operator_id' => $this->operator->id, 'status' => 'in_progress']);
        $snapshot = ['OK', 'NG'];
        $item = PmExecutionItem::query()->create(['pm_execution_id' => $execution->id, 'pm_checksheet_part_id' => $this->standard->part_id, 'pm_checksheet_standard_id' => $this->standard->id, 'part_name_snapshot' => 'Part Snapshot', 'standard_name_snapshot' => 'Standard Snapshot', 'input_type_snapshot' => 'action', 'action_options_snapshot' => $snapshot]);

        $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Snapshot Aman', 'actions' => $this->payload($actions)])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($snapshot, $item->fresh()->action_options_snapshot);
    }

    public function test_operator_is_denied_and_admin_can_read_preset_index(): void
    {
        $this->actingAsPrime($this->operator)->get('/pm/master-checksheet/action-presets')->assertRedirect('/403');
        $this->actingAsPrime($this->operator)->post('/pm/master-checksheet/action-presets', [])->assertRedirect('/403');
        $this->actingAsPrime($this->admin)->get('/pm/master-checksheet/action-presets')->assertOk()->assertJsonPath('data', []);
    }

    public function test_preset_rejects_legacy_inactive_unrated_and_maintenance_rating_members(): void
    {
        $actions = $this->actions();
        $legacy = PmAction::query()->create(['action_label' => 'LEGACY']);
        $inactive = PmAction::query()->create(['action_label' => 'INACTIVE', 'category' => PmAction::CATEGORY_MAINTENANCE, 'is_active' => false]);

        foreach ([
            [...$this->payload($actions), ['id' => $legacy->id, 'semantic_code' => 'ok']],
            [...$this->payload($actions), ['id' => $inactive->id, 'semantic_code' => null]],
            [['id' => $actions['ok']->id, 'semantic_code' => 'ok']],
            [['id' => $actions['ok']->id, 'semantic_code' => 'ng']],
            [['id' => $actions['ok']->id, 'semantic_code' => 'ok'], ['id' => $actions['ng']->id, 'semantic_code' => 'ng'], ['id' => $actions['maintenance']->id, 'semantic_code' => 'ng']],
            [['id' => $actions['ok']->id, 'semantic_code' => null], ['id' => $actions['ng']->id, 'semantic_code' => 'ng']],
        ] as $index => $members) {
            $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Tidak Valid '.$index, 'actions' => $members])->assertSessionHasErrors('actions');
        }
        $this->assertDatabaseCount('pm_action_presets', 0);
    }

    public function test_duplicate_member_is_rejected(): void
    {
        $actions = $this->actions();
        $members = [...$this->payload($actions), ['id' => $actions['ok']->id, 'semantic_code' => 'ng']];
        $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Duplikat', 'actions' => $members])->assertSessionHasErrors('actions.0.id');
        $this->assertDatabaseCount('pm_action_presets', 0);
    }

    public function test_preset_accepts_maintenance_only_and_rejects_empty_member_list(): void
    {
        $actions = $this->actions();
        $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Tanpa Anggota', 'actions' => []])->assertSessionHasErrors('actions');
        $this->actingAsPrime($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Maintenance Valid', 'actions' => [['id' => $actions['maintenance']->id, 'semantic_code' => null]]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$actions['maintenance']->id], PmActionPreset::query()->where('preset_name', 'Maintenance Valid')->firstOrFail()->actions->pluck('id')->all());
        $this->assertDatabaseCount('pm_action_presets', 1);
    }

    public function test_admin_preset_index_returns_pagination_and_pivot_semantic_codes(): void
    {
        $actions = $this->actions();
        for ($index = 1; $index <= 11; $index++) {
            $preset = PmActionPreset::query()->create(['preset_name' => sprintf('Preset %02d', $index)]);
            $preset->actions()->sync([
                $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
                $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
                $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 3, 'semantic_code' => null],
            ]);
        }

        $this->actingAsPrime($this->admin)->get('/pm/master-checksheet/action-presets?preset_page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.actions.0.semantic_code', 'ok')
            ->assertJsonPath('data.0.actions.1.semantic_code', 'ng')
            ->assertJsonPath('data.0.actions.2.semantic_code', null);
    }

    public function test_admin_preset_index_returns_pivot_value_even_when_global_semantic_differs(): void
    {
        $action = PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => 'ng']);
        $other = PmAction::query()->create(['action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION]);
        $preset = PmActionPreset::query()->create(['preset_name' => 'Pivot menang']);
        $preset->actions()->sync([
            $action->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $other->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);

        $this->actingAsPrime($this->admin)->get('/pm/master-checksheet/action-presets')
            ->assertOk()
            ->assertJsonPath('data.0.actions.0.semantic_code', 'ok');
    }

    public function test_condition_only_index_returns_active_condition_presets_with_ordered_members(): void
    {
        $actions = $this->actions();
        $conditionPreset = PmActionPreset::query()->create(['preset_name' => 'A Condition', 'is_active' => true]);
        $conditionPreset->actions()->sync([
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
        ]);
        $mixedPreset = PmActionPreset::query()->create(['preset_name' => 'B Mixed', 'is_active' => true]);
        $mixedPreset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 2, 'semantic_code' => null],
        ]);
        PmActionPreset::query()->create(['preset_name' => 'C Empty', 'is_active' => true]);
        $inactivePreset = PmActionPreset::query()->create(['preset_name' => 'D Inactive', 'is_active' => false]);
        $inactivePreset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);

        $this->actingAsPrime($this->admin)
            ->getJson('/pm/master-checksheet/action-presets?condition_only=1')
            ->assertOk()
            ->assertJsonPath('data.0.preset_name', 'A Condition')
            ->assertJsonPath('data.0.actions.0.id', $actions['ok']->id)
            ->assertJsonPath('data.0.actions.0.semantic_code', 'ok')
            ->assertJsonPath('data.0.actions.1.id', $actions['ng']->id)
            ->assertJsonPath('data.0.actions.1.semantic_code', 'ng')
            ->assertJsonCount(1, 'data');
    }

    public function test_condition_only_index_exposes_later_matching_preset_pages(): void
    {
        $actions = $this->actions();
        for ($index = 1; $index <= 11; $index++) {
            $preset = PmActionPreset::query()->create([
                'preset_name' => sprintf('Condition %02d', $index),
                'is_active' => true,
            ]);
            $preset->actions()->sync([
                $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
                $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
            ]);
        }

        $this->actingAsPrime($this->admin)
            ->getJson('/pm/master-checksheet/action-presets?condition_only=1&preset_page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.preset_name', 'Condition 11');
    }

    /** Membuat preset bernama "Preset 01..N" beserta anggota Condition agar pagination dapat diuji. */
    private function createConditionPresets(int $count, bool $active = false): void
    {
        $actions = $this->actions();

        for ($index = 1; $index <= $count; $index++) {
            $preset = PmActionPreset::query()->create([
                'preset_name' => sprintf('Preset %02d', $index),
                'is_active' => $active,
            ]);
            $preset->actions()->sync([
                $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
                $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
            ]);
        }
    }

    public function test_preset_index_paginates_on_preset_page_and_ignores_action_page_parameter(): void
    {
        $this->createConditionPresets(11);

        $this->actingAsPrime($this->admin)->getJson('/pm/master-checksheet/action-presets?preset_page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.preset_name', 'Preset 11');

        // `page` adalah milik tabel Daftar Action; daftar Preset tidak boleh ikut berpindah.
        $this->actingAsPrime($this->admin)->getJson('/pm/master-checksheet/action-presets?page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('data.0.preset_name', 'Preset 01');

        $this->actingAsPrime($this->admin)->getJson('/pm/master-checksheet/action-presets?page=2&preset_page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 2);
    }

    public function test_preset_index_covers_every_preset_exactly_once_across_preset_pages(): void
    {
        $this->createConditionPresets(21);

        $names = [];
        foreach ([1, 2, 3] as $presetPage) {
            $response = $this->actingAsPrime($this->admin)
                ->getJson('/pm/master-checksheet/action-presets?preset_page='.$presetPage)
                ->assertOk()
                ->assertJsonPath('current_page', $presetPage);

            foreach ($response->json('data') as $preset) {
                $names[] = $preset['preset_name'];
            }
        }

        // Urutan stabil: tidak ada preset yang hilang maupun terduplikasi antar halaman.
        $this->assertCount(21, $names);
        $this->assertSame(array_values(array_unique($names)), $names);
    }

    public function test_preset_index_out_of_range_preset_page_returns_empty_data_with_total(): void
    {
        $this->createConditionPresets(3);

        // Kontrak ini yang dipakai frontend untuk kembali ke halaman terakhir yang valid.
        $this->actingAsPrime($this->admin)->getJson('/pm/master-checksheet/action-presets?preset_page=9')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('total', 3)
            ->assertJsonPath('last_page', 1);
    }

    public function test_preset_search_finds_preset_that_sorts_beyond_first_preset_page(): void
    {
        $this->createConditionPresets(11);

        $this->actingAsPrime($this->admin)->getJson('/pm/master-checksheet/action-presets?search=Preset 11')
            ->assertOk()
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.preset_name', 'Preset 11');
    }

    public function test_wizard_walk_reads_every_active_condition_preset_across_preset_pages(): void
    {
        $this->createConditionPresets(12, true);

        // Meniru loadConditionPresets(): menelusuri preset_page sampai last_page.
        $names = [];
        $presetPage = 1;
        do {
            $response = $this->actingAsPrime($this->admin)
                ->getJson('/pm/master-checksheet/action-presets?condition_only=1&preset_page='.$presetPage)
                ->assertOk();

            foreach ($response->json('data') as $preset) {
                if (($preset['is_active'] ?? false) === true) {
                    $names[] = $preset['preset_name'];
                }
            }

            $lastPage = (int) $response->json('last_page');
            $presetPage++;
        } while ($presetPage <= $lastPage);

        $this->assertCount(12, $names);
        $this->assertSame(array_values(array_unique($names)), $names);
    }

    public function test_valid_update_reorders_members_and_invalid_update_is_atomic(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Sebelum']);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 3, 'semantic_code' => null],
        ]);

        $this->actingAsPrime($this->admin)->put('/pm/master-checksheet/action-presets/'.$preset->id, ['preset_name' => 'Sesudah', 'actions' => [
            ['id' => $actions['ng']->id, 'semantic_code' => 'ng'],
            ['id' => $actions['maintenance']->id, 'semantic_code' => null],
            ['id' => $actions['ok']->id, 'semantic_code' => 'ok'],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Sesudah', $preset->fresh()->preset_name);
        $this->assertSame([$actions['ng']->id, $actions['maintenance']->id, $actions['ok']->id], $preset->fresh()->actions->pluck('id')->all());

        $log = DB::table('user_activity_logs')->where('module_name', 'master_action_preset')->where('action', 'update')->where('record_id', $preset->id)->first();
        $this->assertNotNull($log);
        $oldValues = json_decode((string) $log->old_values, true);
        $newValues = json_decode((string) $log->new_values, true);
        $this->assertSame([
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance', 'position' => 3, 'semantic_code' => null],
        ], $oldValues['actions']);
        $this->assertSame([
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 1, 'semantic_code' => 'ng'],
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance', 'position' => 2, 'semantic_code' => null],
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 3, 'semantic_code' => 'ok'],
        ], $newValues['actions']);

        $this->actingAsPrime($this->admin)->put('/pm/master-checksheet/action-presets/'.$preset->id, ['preset_name' => 'Maintenance Saja', 'actions' => [['id' => $actions['maintenance']->id, 'semantic_code' => null]]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Maintenance Saja', $preset->fresh()->preset_name);
        $this->assertSame([$actions['maintenance']->id], $preset->fresh()->actions->pluck('id')->all());

        // Update yang tidak menyertakan penilaian NG ditolak secara atomik.
        $beforeName = $preset->fresh()->preset_name;
        $beforeMembers = $preset->fresh()->actions()->orderByPivot('position')->get()->map(fn ($action): int => $action->id)->all();
        $this->actingAsPrime($this->admin)
            ->put('/pm/master-checksheet/action-presets/'.$preset->id, ['preset_name' => 'Rusak', 'actions' => [['id' => $actions['ok']->id, 'semantic_code' => 'ok'], ['id' => $actions['ng']->id, 'semantic_code' => 'ok']]])
            ->assertSessionHasErrors('actions');

        $this->assertSame($beforeName, $preset->fresh()->preset_name);
        $this->assertSame($beforeMembers, $preset->fresh()->actions()->orderByPivot('position')->get()->map(fn ($action): int => $action->id)->all());
    }

    public function test_update_one_preset_does_not_change_another_preset_assessment(): void
    {
        $actions = $this->actions();
        $first = PmActionPreset::query()->create(['preset_name' => 'Pertama']);
        $first->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);
        $second = PmActionPreset::query()->create(['preset_name' => 'Kedua']);
        $second->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);
        $secondBefore = DB::table('pm_action_preset_actions')
            ->where('pm_action_preset_id', $second->id)
            ->orderBy('position')
            ->get(['pm_action_id', 'category', 'position', 'semantic_code'])
            ->toArray();

        $this->actingAsPrime($this->admin)->put('/pm/master-checksheet/action-presets/'.$first->id, ['preset_name' => 'Pertama', 'actions' => [
            ['id' => $actions['ok']->id, 'semantic_code' => 'ng'],
            ['id' => $actions['ng']->id, 'semantic_code' => 'ok'],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('ng', $first->fresh()->actions()->whereKey($actions['ok']->id)->firstOrFail()->pivot->semantic_code);
        $this->assertSame('ok', $first->fresh()->actions()->whereKey($actions['ng']->id)->firstOrFail()->pivot->semantic_code);
        $secondAfter = DB::table('pm_action_preset_actions')
            ->where('pm_action_preset_id', $second->id)
            ->orderBy('position')
            ->get(['pm_action_id', 'category', 'position', 'semantic_code'])
            ->toArray();
        $this->assertEquals($secondBefore, $secondAfter);
    }

    public function test_create_audit_snapshot_follows_submitted_position_order(): void
    {
        $actions = $this->actions();

        $this->actingAsPrime($this->admin)
            ->post('/pm/master-checksheet/action-presets', [
                'preset_name' => 'Urutan Audit',
                'actions' => [
                    ['id' => $actions['ng']->id, 'semantic_code' => 'ng'],
                    ['id' => $actions['maintenance']->id, 'semantic_code' => null],
                    ['id' => $actions['ok']->id, 'semantic_code' => 'ok'],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $preset = PmActionPreset::query()->where('preset_name', 'Urutan Audit')->firstOrFail();
        $log = DB::table('user_activity_logs')
            ->where('module_name', 'master_action_preset')
            ->where('action', 'create')
            ->where('record_id', $preset->id)
            ->first();
        $this->assertNotNull($log);
        $newValues = json_decode((string) $log->new_values, true);
        $this->assertSame([
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 1, 'semantic_code' => 'ng'],
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance', 'position' => 2, 'semantic_code' => null],
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 3, 'semantic_code' => 'ok'],
        ], $newValues['actions']);
    }

    public function test_update_audit_snapshot_follows_position_not_action_id(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Audit Urutan']);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ng'],
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 3, 'semantic_code' => null],
        ]);

        $this->actingAsPrime($this->admin)
            ->put('/pm/master-checksheet/action-presets/'.$preset->id, [
                'preset_name' => 'Audit Urutan',
                'actions' => [
                    ['id' => $actions['maintenance']->id, 'semantic_code' => null],
                    ['id' => $actions['ok']->id, 'semantic_code' => 'ok'],
                    ['id' => $actions['ng']->id, 'semantic_code' => 'ng'],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $log = DB::table('user_activity_logs')
            ->where('module_name', 'master_action_preset')
            ->where('action', 'update')
            ->where('record_id', $preset->id)
            ->first();
        $this->assertNotNull($log);
        $oldValues = json_decode((string) $log->old_values, true);
        $newValues = json_decode((string) $log->new_values, true);
        $this->assertSame([
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 1, 'semantic_code' => 'ng'],
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 2, 'semantic_code' => 'ok'],
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance', 'position' => 3, 'semantic_code' => null],
        ], $oldValues['actions']);
        $this->assertSame([
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance', 'position' => 1, 'semantic_code' => null],
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 2, 'semantic_code' => 'ok'],
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 3, 'semantic_code' => 'ng'],
        ], $newValues['actions']);
    }

    public function test_maintenance_only_preset_can_be_reactivated(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Maintenance Dinonaktifkan', 'is_active' => false]);
        $preset->actions()->sync([$actions['maintenance']->id => ['category' => 'maintenance', 'position' => 1, 'semantic_code' => null]]);

        $this->actingAsPrime($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($preset->fresh()->is_active);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'master_action_preset', 'action' => 'activate', 'record_id' => $preset->id]);
    }

    public function test_admin_can_toggle_preset_and_audit_status_change(): void
    {
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Aktif']);
        $this->actingAsPrime($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')->assertRedirect();
        $this->assertFalse($preset->fresh()->is_active);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'master_action_preset', 'action' => 'deactivate', 'record_id' => $preset->id]);
    }

    public function test_toggle_rolls_back_when_audit_logging_fails(): void
    {
        $preset = PmActionPreset::query()->create(['preset_name' => 'Audit gagal']);
        $this->mock(ActivityLogService::class)->shouldReceive('log')->once()->andThrow(new \RuntimeException('Audit gagal'));

        try {
            $this->withoutExceptionHandling()->actingAsPrime($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle');
            $this->fail('Kegagalan audit seharusnya membatalkan perubahan status.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit gagal', $exception->getMessage());
        }

        $this->assertTrue($preset->fresh()->is_active);
        $this->assertDatabaseCount('user_activity_logs', 0);
    }

    public function test_inactive_preset_retains_members_when_referenced_action_is_deactivated(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Nonaktif']);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 3, 'semantic_code' => null],
        ]);
        $this->actingAsPrime($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')->assertRedirect();
        $this->assertFalse($preset->fresh()->is_active);

        $actions['ok']->update(['is_active' => false]);

        $this->assertDatabaseHas('pm_action_preset_actions', ['pm_action_preset_id' => $preset->id, 'pm_action_id' => $actions['ok']->id]);
        $this->assertFalse($actions['ok']->fresh()->is_active);
        $this->assertFalse(PmActionPreset::query()->whereKey($preset->id)->value('is_active'));
    }

    public function test_reactivation_rejects_inactive_members_and_preserves_membership(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Bangkit']);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);
        $preset->update(['is_active' => false]);
        $actions['ok']->update(['is_active' => false]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')
            ->assertSessionHasErrors('actions');

        $this->assertFalse($preset->fresh()->is_active);
        $this->assertDatabaseHas('pm_action_preset_actions', ['pm_action_preset_id' => $preset->id, 'pm_action_id' => $actions['ok']->id]);
        $this->assertSame(0, DB::table('user_activity_logs')->where('module_name', 'master_action_preset')->count());
    }

    public function test_reactivation_rejects_condition_with_unresolved_pivot_assessment(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Belum dinilai', 'is_active' => false]);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => null],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')
            ->assertSessionHasErrors('actions');

        $this->assertFalse($preset->fresh()->is_active);
        $this->assertNull(DB::table('pm_action_preset_actions')->where('pm_action_preset_id', $preset->id)->where('pm_action_id', $actions['ok']->id)->value('semantic_code'));
    }

    public function test_reactivation_succeeds_when_members_are_currently_valid(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Valid']);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);
        $preset->update(['is_active' => false]);

        $this->actingAsPrime($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')->assertRedirect();

        $this->assertTrue($preset->fresh()->is_active);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'master_action_preset', 'action' => 'activate', 'record_id' => $preset->id]);
        $log = DB::table('user_activity_logs')->where('module_name', 'master_action_preset')->where('action', 'activate')->where('record_id', $preset->id)->first();
        $this->assertNotNull($log);
        $oldValues = json_decode((string) $log->old_values, true);
        $newValues = json_decode((string) $log->new_values, true);
        $expectedMembers = [
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ];
        $this->assertSame($expectedMembers, $oldValues['actions']);
        $this->assertSame($expectedMembers, $newValues['actions']);
        $this->assertFalse($oldValues['is_active']);
        $this->assertTrue($newValues['is_active']);
    }

    public function test_rejected_update_leaves_membership_and_name_unchanged(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Sebelum']);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);
        $before = $preset->actions()->orderByPivot('position')->get()->map(fn ($action): int => $action->id)->all();

        $this->actingAsPrime($this->admin)
            ->put('/pm/master-checksheet/action-presets/'.$preset->id, [
                'preset_name' => 'Sesudah',
                'actions' => [['id' => $actions['ok']->id, 'semantic_code' => 'ok'], ['id' => $actions['maintenance']->id, 'semantic_code' => null]],
            ])
            ->assertSessionHasErrors('actions');

        $this->assertSame('Sebelum', $preset->fresh()->preset_name);
        $this->assertSame($before, $preset->fresh()->actions()->orderByPivot('position')->get()->map(fn ($action): int => $action->id)->all());
    }
}
