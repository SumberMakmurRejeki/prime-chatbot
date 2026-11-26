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

    /** @return array{ok:PmAction,ng:PmAction,maintenance:PmAction} */
    private function actions(): array
    {
        return [
            'ok' => PmAction::query()->create(['action_label' => 'OK', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => 'ok']),
            'ng' => PmAction::query()->create(['action_label' => 'NG', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => 'ng']),
            'maintenance' => PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]),
        ];
    }

    /** @param array{ok:PmAction,ng:PmAction,maintenance:PmAction} $actions */
    private function payload(array $actions): array
    {
        return [
            ['id' => $actions['ok']->id, 'category' => 'condition'],
            ['id' => $actions['ng']->id, 'category' => 'condition'],
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance'],
        ];
    }

    public function test_admin_can_create_ordered_preset_and_existing_standard_is_unchanged(): void
    {
        $actions = $this->actions();
        $this->standard->actions()->sync([$actions['ok']->id => ['position' => 1]]);
        $beforeOptions = $this->standard->getRawOriginal('action_options');
        $beforePivot = $this->standard->actions()->pluck('pm_actions.id')->all();

        $this->actingAs($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Maintenance Umum', 'actions' => $this->payload($actions)])->assertRedirect()->assertSessionHasNoErrors();

        $preset = PmActionPreset::query()->firstOrFail();
        $this->assertSame([$actions['ok']->id, $actions['ng']->id, $actions['maintenance']->id], $preset->actions->pluck('id')->all());
        $this->assertSame($beforeOptions, $this->standard->fresh()->getRawOriginal('action_options'));
        $this->assertSame($beforePivot, $this->standard->fresh()->actions()->pluck('pm_actions.id')->all());
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'master_action_preset', 'action' => 'create', 'record_id' => $preset->id]);
    }

    public function test_admin_can_create_condition_only_preset(): void
    {
        $actions = $this->actions();

        $this->actingAs($this->admin)->post('/pm/master-checksheet/action-presets', [
            'preset_name' => 'Pengecekan Kondisi',
            'actions' => [
                ['id' => $actions['ok']->id, 'category' => 'condition'],
                ['id' => $actions['ng']->id, 'category' => 'condition'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $preset = PmActionPreset::query()->firstOrFail();
        $this->assertSame([$actions['ok']->id, $actions['ng']->id], $preset->actions->pluck('id')->all());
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

        $this->actingAs($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Snapshot Aman', 'actions' => $this->payload($actions)])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($snapshot, $item->fresh()->action_options_snapshot);
    }

    public function test_operator_is_denied_and_admin_can_read_preset_index(): void
    {
        $this->actingAs($this->operator)->get('/pm/master-checksheet/action-presets')->assertRedirect('/403');
        $this->actingAs($this->operator)->post('/pm/master-checksheet/action-presets', [])->assertRedirect('/403');
        $this->actingAs($this->admin)->get('/pm/master-checksheet/action-presets')->assertOk()->assertJsonPath('data', []);
    }

    public function test_preset_rejects_legacy_inactive_and_category_mismatch_members(): void
    {
        $actions = $this->actions();
        $legacy = PmAction::query()->create(['action_label' => 'LEGACY']);
        $inactive = PmAction::query()->create(['action_label' => 'INACTIVE', 'category' => PmAction::CATEGORY_MAINTENANCE, 'is_active' => false]);

        foreach ([
            [...$this->payload($actions), ['id' => $legacy->id, 'category' => 'condition']],
            [...$this->payload($actions), ['id' => $inactive->id, 'category' => 'maintenance']],
            [['id' => $actions['ok']->id, 'category' => 'condition'], ['id' => $actions['ng']->id, 'category' => 'condition'], ['id' => $actions['maintenance']->id, 'category' => 'condition']],
        ] as $members) {
            $this->actingAs($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Tidak Valid '.uniqid(), 'actions' => $members])->assertSessionHasErrors('actions');
        }

        $this->assertDatabaseCount('pm_action_presets', 0);
    }

    public function test_preset_rejects_duplicate_member_and_missing_ng_condition(): void
    {
        $actions = $this->actions();
        $this->actingAs($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Duplikat', 'actions' => [...$this->payload($actions), ['id' => $actions['ok']->id, 'category' => 'condition']]])->assertSessionHasErrors('actions.0.id');
        $this->actingAs($this->admin)->post('/pm/master-checksheet/action-presets', ['preset_name' => 'Tanpa NG', 'actions' => [['id' => $actions['ok']->id, 'category' => 'condition'], ['id' => $actions['maintenance']->id, 'category' => 'maintenance']]])->assertSessionHasErrors('actions');
        $this->assertDatabaseCount('pm_action_presets', 0);
    }

    public function test_admin_preset_index_returns_pagination_and_semantic_codes(): void
    {
        $actions = $this->actions();
        for ($index = 1; $index <= 11; $index++) {
            $preset = PmActionPreset::query()->create(['preset_name' => sprintf('Preset %02d', $index)]);
            $preset->actions()->sync([
                $actions['ok']->id => ['category' => 'condition', 'position' => 1],
                $actions['ng']->id => ['category' => 'condition', 'position' => 2],
                $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 3],
            ]);
        }

        $this->actingAs($this->admin)->get('/pm/master-checksheet/action-presets?page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.actions.0.semantic_code', 'ok');
    }

    public function test_valid_update_reorders_members_and_invalid_update_is_atomic(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Sebelum']);
        $preset->actions()->sync([$actions['ok']->id => ['category' => 'condition', 'position' => 1], $actions['ng']->id => ['category' => 'condition', 'position' => 2], $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 3]]);

        $this->actingAs($this->admin)->put('/pm/master-checksheet/action-presets/'.$preset->id, ['preset_name' => 'Sesudah', 'actions' => [['id' => $actions['ng']->id, 'category' => 'condition'], ['id' => $actions['maintenance']->id, 'category' => 'maintenance'], ['id' => $actions['ok']->id, 'category' => 'condition']]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Sesudah', $preset->fresh()->preset_name);
        $this->assertSame([$actions['ng']->id, $actions['maintenance']->id, $actions['ok']->id], $preset->fresh()->actions->pluck('id')->all());
        $log = DB::table('user_activity_logs')->where('module_name', 'master_action_preset')->where('action', 'update')->where('record_id', $preset->id)->first();
        $this->assertNotNull($log);
        $oldValues = json_decode((string) $log->old_values, true);
        $newValues = json_decode((string) $log->new_values, true);
        $this->assertSame([
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 1],
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 2],
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance', 'position' => 3],
        ], $oldValues['actions']);
        $this->assertSame([
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 1],
            ['id' => $actions['maintenance']->id, 'category' => 'maintenance', 'position' => 2],
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 3],
        ], $newValues['actions']);

        $this->actingAs($this->admin)->put('/pm/master-checksheet/action-presets/'.$preset->id, ['preset_name' => 'Rusak', 'actions' => [['id' => $actions['maintenance']->id, 'category' => 'maintenance']]])->assertSessionHasErrors('actions');
        $this->assertSame('Sesudah', $preset->fresh()->preset_name);
        $this->assertSame([$actions['ng']->id, $actions['maintenance']->id, $actions['ok']->id], $preset->fresh()->actions->pluck('id')->all());
    }

    public function test_admin_can_toggle_preset_and_audit_status_change(): void
    {
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Aktif']);
        $this->actingAs($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')->assertRedirect();
        $this->assertFalse($preset->fresh()->is_active);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'master_action_preset', 'action' => 'deactivate', 'record_id' => $preset->id]);
    }

    public function test_toggle_rolls_back_when_audit_logging_fails(): void
    {
        $preset = PmActionPreset::query()->create(['preset_name' => 'Audit gagal']);
        $this->mock(ActivityLogService::class)->shouldReceive('log')->once()->andThrow(new \RuntimeException('Audit gagal'));

        try {
            $this->withoutExceptionHandling()->actingAs($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle');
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
            $actions['ok']->id => ['category' => 'condition', 'position' => 1],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2],
            $actions['maintenance']->id => ['category' => 'maintenance', 'position' => 3],
        ]);
        $this->actingAs($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')->assertRedirect();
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
            $actions['ok']->id => ['category' => 'condition', 'position' => 1],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2],
        ]);
        $preset->update(['is_active' => false]);
        $actions['ok']->update(['is_active' => false]);

        $this->actingAs($this->admin)
            ->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')
            ->assertSessionHasErrors('actions');

        $this->assertFalse($preset->fresh()->is_active);
        $this->assertDatabaseHas('pm_action_preset_actions', ['pm_action_preset_id' => $preset->id, 'pm_action_id' => $actions['ok']->id]);
        $this->assertSame(0, DB::table('user_activity_logs')->where('module_name', 'master_action_preset')->count());
    }

    public function test_reactivation_succeeds_when_members_are_currently_valid(): void
    {
        $actions = $this->actions();
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Valid']);
        $preset->actions()->sync([
            $actions['ok']->id => ['category' => 'condition', 'position' => 1],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2],
        ]);
        $preset->update(['is_active' => false]);

        $this->actingAs($this->admin)->patch('/pm/master-checksheet/action-presets/'.$preset->id.'/toggle')->assertRedirect();

        $this->assertTrue($preset->fresh()->is_active);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'master_action_preset', 'action' => 'activate', 'record_id' => $preset->id]);
        $log = DB::table('user_activity_logs')->where('module_name', 'master_action_preset')->where('action', 'activate')->where('record_id', $preset->id)->first();
        $this->assertNotNull($log);
        $oldValues = json_decode((string) $log->old_values, true);
        $newValues = json_decode((string) $log->new_values, true);
        $expectedMembers = [
            ['id' => $actions['ok']->id, 'category' => 'condition', 'position' => 1],
            ['id' => $actions['ng']->id, 'category' => 'condition', 'position' => 2],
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
            $actions['ok']->id => ['category' => 'condition', 'position' => 1],
            $actions['ng']->id => ['category' => 'condition', 'position' => 2],
        ]);
        $before = $preset->actions()->orderByPivot('position')->get()->map(fn ($action): int => $action->id)->all();

        $this->actingAs($this->admin)
            ->put('/pm/master-checksheet/action-presets/'.$preset->id, [
                'preset_name' => 'Sesudah',
                'actions' => [['id' => $actions['ok']->id, 'category' => 'condition'], ['id' => $actions['maintenance']->id, 'category' => 'maintenance']],
            ])
            ->assertSessionHasErrors('actions');

        $this->assertSame('Sebelum', $preset->fresh()->preset_name);
        $this->assertSame($before, $preset->fresh()->actions()->orderByPivot('position')->get()->map(fn ($action): int => $action->id)->all());
    }
}
