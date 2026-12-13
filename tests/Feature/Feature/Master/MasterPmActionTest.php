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
use App\Models\User;
use App\Services\Auth\ActivityLogService;
use Database\Seeders\PmConditionActionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MasterPmActionTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected PmChecksheetStandard $standard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create([
            'name' => 'Admin PRIME',
            'username' => 'admin.prime',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator PRIME',
            'username' => 'operator.prime',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $location = Location::query()->create([
            'location_code' => 'LOC-01',
            'location_name' => 'Line 1',
            'is_active' => true,
        ]);

        $machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MC-01',
            'machine_name' => 'Sealing Machine',
            'qr_token' => 'qr-mc-01',
            'is_active' => true,
        ]);

        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'PM-CH-01',
            'checksheet_name' => 'Checksheet MC-01',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $assignment = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $machine->id,
            'created_by' => $this->admin->id,
        ]);

        $part = PmChecksheetPart::query()->create([
            'pm_checksheet_machine_id' => $assignment->id,
            'part_name' => 'Part 1',
            'is_active' => true,
        ]);

        $this->standard = PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $part->id,
            'standard_name' => 'Kondisi Gearbox',
            'input_type' => 'action',
            'action_options' => ['OK', 'REPAIR'],
            'is_required' => true,
            'is_active' => true,
        ]);
    }

    public function test_admin_can_open_master_action_page_and_others_are_denied(): void
    {
        $action = PmAction::query()->create(['action_label' => 'REPAIR']);

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Action/Index')
                ->where('actions.data.0.id', $action->id)
                ->where('actions.data.0.action_label', 'REPAIR')
                ->where('actions.data.0.is_active', true)
                ->where('filters.search', '')
                ->has('actions.links')
                ->has('notificationEndpoints'));

        $this->actingAsPrime($this->operator)
            ->get('/pm/master-checksheet/actions')
            ->assertRedirect('/403');
    }

    public function test_master_action_page_form_creates_action_and_redirects_with_flash_message(): void
    {
        $this->actingAsPrime($this->admin)
            ->post('/pm/master-checksheet/actions', ['action_label' => ' cek   oli ', 'category' => 'maintenance'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('flash_success');

        $this->assertDatabaseHas('pm_actions', ['action_label' => 'CEK OLI']);

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Action/Index')
                ->where('actions.data.0.action_label', 'CEK OLI')
                ->where('flash.success', 'Master Action berhasil dibuat.'));

        $this->actingAsPrime($this->operator)
            ->get('/pm/master-checksheet/actions')
            ->assertRedirect('/403');
    }

    public function test_master_action_page_keeps_comma_label_as_one_action(): void
    {
        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Action/Index')
                ->where('filters.search', '')
                ->where('storeUrl', url('/pm/master-checksheet/actions')));

        $this->actingAsPrime($this->admin)
            ->post('/pm/master-checksheet/actions', ['action_label' => 'OK, NG, TAMBAH OLI', 'category' => 'maintenance'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('pm_actions', 1);
        $this->assertDatabaseHas('pm_actions', ['action_label' => 'OK, NG, TAMBAH OLI']);
    }

    public function test_inline_action_creation_returns_catalog_data_and_json_validation_errors(): void
    {
        $created = $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', [
                'action_label' => '  TAMBAH OLI  ',
                'category' => 'maintenance',
            ])
            ->assertCreated()
            ->assertJsonStructure(['id', 'action_label', 'category', 'semantic_code', 'is_active'])
            ->assertJsonPath('action_label', 'TAMBAH OLI')
            ->assertJsonPath('category', 'maintenance')
            ->assertJsonPath('semantic_code', null)
            ->assertJsonPath('is_active', true);

        $this->assertDatabaseHas('pm_actions', [
            'id' => $created->json('id'),
            'action_label' => 'TAMBAH OLI',
            'category' => 'maintenance',
            'semantic_code' => null,
        ]);

        $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', ['action_label' => '', 'category' => 'condition'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('action_label');

        $this->assertDatabaseCount('pm_actions', 1);
    }

    /**
     * Kontrak props Inertia: pencarian tetap dieksekusi server dan hanya baris
     * yang cocok yang dikirim ke halaman Vue.
     */
    public function test_master_action_page_filters_actions_on_the_server(): void
    {
        PmAction::query()->create(['action_label' => 'GANTI BEARING']);
        PmAction::query()->create(['action_label' => 'TAMBAH OLI']);

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions?search=bearing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Action/Index')
                ->where('filters.search', 'bearing')
                ->has('actions.data', 1)
                ->where('actions.data.0.action_label', 'GANTI BEARING'));
    }

    public function test_master_action_status_defaults_to_all_and_invalid_values_are_normalized(): void
    {
        $active = PmAction::query()->create(['action_label' => 'ACTIVE', 'is_active' => true]);
        $inactive = PmAction::query()->create(['action_label' => 'INACTIVE', 'is_active' => false]);

        foreach (['', 'all', 'unexpected'] as $status) {
            $url = '/pm/master-checksheet/actions'.($status === '' ? '' : '?status='.$status);
            $this->actingAsPrime($this->admin)
                ->get($url)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Master/Action/Index')
                    ->where('filters.search', '')
                    ->where('filters.status', 'all')
                    ->where('actions.total', 2)
                    ->where('actions.data.0.id', $active->id)
                    ->where('actions.data.0.is_active', true)
                    ->where('actions.data.1.id', $inactive->id)
                    ->where('actions.data.1.is_active', false));
        }

        // Parameter status tanpa nilai (mis. tautan lama) juga harus diperlakukan
        // sebagai 'Semua', bukan men-trigger error.
        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions?status=')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'all')
                ->where('actions.total', 2));
    }

    public function test_action_page_exposes_preset_choices_without_provisioning_props(): void
    {
        PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION]);

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions?search=NO-MATCH&category=maintenance&status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('presetActions.0.action_label', 'NORMAL')
                ->where('presetActions.0.semantic_code', null)
                ->missing('conditionProvisioning'));
    }

    public function test_master_action_status_filters_active_and_inactive_with_search(): void
    {
        $activeMatch = PmAction::query()->create(['action_label' => 'BEARING ACTIVE', 'is_active' => true]);
        PmAction::query()->create(['action_label' => 'BEARING INACTIVE', 'is_active' => false]);
        PmAction::query()->create(['action_label' => 'OTHER ACTIVE', 'is_active' => true]);
        $inactiveMatch = PmAction::query()->create(['action_label' => 'FILTER INACTIVE', 'is_active' => false]);

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions?search=bearing&status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', 'bearing')
                ->where('filters.status', 'active')
                ->where('actions.total', 1)
                ->where('actions.data.0.id', $activeMatch->id)
                ->where('actions.data.0.action_label', 'BEARING ACTIVE')
                ->where('actions.data.0.is_active', true));

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions?search=filter&status=inactive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', 'filter')
                ->where('filters.status', 'inactive')
                ->where('actions.total', 1)
                ->where('actions.data.0.id', $inactiveMatch->id)
                ->where('actions.data.0.action_label', 'FILTER INACTIVE')
                ->where('actions.data.0.is_active', false));

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions?search=missing&status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'active')
                ->where('actions.total', 0)
                ->has('actions.data', 0));
    }

    public function test_master_action_status_pagination_retains_status_and_search(): void
    {
        foreach (range(1, 11) as $number) {
            PmAction::query()->create(['action_label' => sprintf('PAGE FILTER %02d', $number), 'is_active' => true]);
        }
        PmAction::query()->create(['action_label' => 'PAGE FILTER INACTIVE', 'is_active' => false]);

        $this->actingAsPrime($this->admin)
            ->get('/pm/master-checksheet/actions?search=PAGE%20FILTER&status=active&page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', 'PAGE FILTER')
                ->where('filters.status', 'active')
                ->where('actions.current_page', 2)
                ->where('actions.total', 11)
                ->where('actions.data.0.action_label', 'PAGE FILTER 11')
                ->where('actions.data.0.is_active', true)
                ->where('actions.prev_page_url', fn (string $url): bool => str_contains($url, 'search=PAGE%20FILTER') && str_contains($url, 'status=active')));
    }

    public function test_non_admin_cannot_open_master_action_with_status_filter(): void
    {
        $this->actingAsPrime($this->operator)
            ->get('/pm/master-checksheet/actions?search=restricted&status=inactive')
            ->assertRedirect('/403');
    }

    public function test_master_action_page_form_rejects_blank_label_with_redirect(): void
    {
        $this->actingAsPrime($this->admin)
            ->from('/pm/master-checksheet/actions')
            ->post('/pm/master-checksheet/actions', ['action_label' => '   ', 'category' => 'maintenance'])
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHasErrors('action_label');

        $this->assertDatabaseCount('pm_actions', 0);
    }

    public function test_master_action_page_shows_flash_error_when_deactivation_would_empty_active_standard(): void
    {
        $action = PmAction::query()->create(['action_label' => 'REPAIR']);
        $this->standard->actions()->sync([$action->id => ['position' => 1]]);

        $this->actingAsPrime($this->admin)
            ->patch("/pm/master-checksheet/actions/{$action->id}/nonaktifkan")
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_error');

        $this->assertTrue($action->fresh()->is_active);
    }

    public function test_create_normalizes_label_and_defaults_to_active_with_audit(): void
    {
        $response = $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', ['action_label' => '  ganti   bearing ', 'category' => 'maintenance']);
        $response->assertCreated()->assertJson([
            'action_label' => 'GANTI BEARING',
            'is_active' => true,
        ]);

        $action = PmAction::query()->firstOrFail();
        $this->assertSame('GANTI BEARING', $action->action_label);
        $this->assertTrue($action->is_active);
        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'master_action',
            'action' => 'create',
            'table_name' => 'pm_actions',
            'record_id' => $action->id,
        ]);
    }

    public function test_create_rejects_blank_and_overlength_labels(): void
    {
        $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', ['action_label' => '   ', 'category' => 'maintenance'])
            ->assertJsonValidationErrors('action_label');

        $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', ['action_label' => str_repeat('A', 51), 'category' => 'maintenance'])
            ->assertJsonValidationErrors('action_label');

        $this->assertDatabaseCount('pm_actions', 0);
    }

    public function test_duplicate_canonical_label_is_rejected_even_with_different_spacing_and_case(): void
    {
        PmAction::query()->create(['action_label' => 'GANTI BEARING']);

        $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', ['action_label' => 'ganti  bearing', 'category' => 'maintenance'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('action_label');

        $this->assertDatabaseCount('pm_actions', 1);
    }

    public function test_update_renames_label_and_records_old_and_new_values(): void
    {
        $action = PmAction::query()->create(['action_label' => 'REPAIR LAMA']);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'repair baru'])
            ->assertRedirect('/pm/master-checksheet/actions');

        $this->assertSame('REPAIR BARU', $action->fresh()->action_label);

        $log = DB::table('user_activity_logs')->where('module_name', 'master_action')->where('action', 'update')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('REPAIR LAMA', (string) $log->old_values);
        $this->assertStringContainsString('REPAIR BARU', (string) $log->new_values);
    }

    public function test_deactivation_is_rejected_when_action_belongs_to_an_active_preset(): void
    {
        // Maintenance aktif dipakai agar guard Preset terbukti bekerja tanpa
        // tertutup oleh perlindungan Condition bawaan.
        $maintenance = PmAction::query()->create(['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Aktif']);
        $preset->actions()->sync([
            $maintenance->id => ['category' => 'maintenance', 'position' => 1],
        ]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$maintenance->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_error', 'Master Action masih digunakan oleh Preset aktif "Preset Aktif".');

        $this->assertTrue($maintenance->fresh()->is_active);
        $this->assertDatabaseHas('pm_action_preset_actions', ['pm_action_preset_id' => $preset->id, 'pm_action_id' => $maintenance->id]);
    }

    public function test_condition_action_rename_and_deactivation_follow_relation_guards(): void
    {
        $condition = PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$condition->id, ['action_label' => 'KONDISI NORMAL'])
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHasNoErrors();
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$condition->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_success');

        $fresh = $condition->fresh();
        $this->assertSame('KONDISI NORMAL', $fresh->action_label);
        $this->assertSame(PmAction::CATEGORY_CONDITION, $fresh->category);
        $this->assertNull($fresh->semantic_code);
        $this->assertFalse($fresh->is_active);
    }

    public function test_condition_action_with_active_preset_is_protected_from_deactivation_and_reclassification(): void
    {
        $condition = PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION]);
        $other = PmAction::query()->create(['action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION]);
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Kondisi']);
        $preset->actions()->sync([
            $condition->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $other->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$condition->id.'/nonaktifkan')
            ->assertSessionHasErrors('action');
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$condition->id, [
                'action_label' => 'NORMAL',
                'category' => PmAction::CATEGORY_MAINTENANCE,
            ])
            ->assertSessionHasErrors('category');

        $this->assertTrue($condition->fresh()->is_active);
        $this->assertSame(PmAction::CATEGORY_CONDITION, $condition->fresh()->category);
    }

    public function test_global_semantic_is_rejected_on_update_and_preserved(): void
    {
        $action = PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => 'ok']);
        $beforeAuditCount = DB::table('user_activity_logs')->where('module_name', 'master_action')->count();

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, [
                'action_label' => 'DIUBAH',
                'category' => PmAction::CATEGORY_CONDITION,
                'semantic_code' => 'ng',
            ])
            ->assertSessionHasErrors('semantic_code');

        // semantic_code: null tetap boleh dikirim oleh caller lama dan tidak
        // boleh menghapus nilai global yang sudah tersimpan.
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, [
                'action_label' => 'NORMAL',
                'category' => PmAction::CATEGORY_CONDITION,
                'semantic_code' => null,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('NORMAL', $action->fresh()->action_label);
        $this->assertSame('ok', $action->fresh()->semantic_code);
        $this->assertSame($beforeAuditCount, DB::table('user_activity_logs')->where('module_name', 'master_action')->count());
    }

    public function test_condition_with_historical_semantic_can_be_renamed_without_changing_it(): void
    {
        $action = PmAction::query()->create(['action_label' => 'SEBELUM', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => 'ok']);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'SESUDAH'])
            ->assertSessionHasNoErrors();

        $this->assertSame('SESUDAH', $action->fresh()->action_label);
        $this->assertSame('ok', $action->fresh()->semantic_code);
    }

    public function test_condition_with_historical_semantic_cannot_become_maintenance(): void
    {
        $action = PmAction::query()->create(['action_label' => 'OK', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => 'ok']);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'OK', 'category' => PmAction::CATEGORY_MAINTENANCE])
            ->assertSessionHasErrors('category');

        $this->assertSame(PmAction::CATEGORY_CONDITION, $action->fresh()->category);
        $this->assertSame('ok', $action->fresh()->semantic_code);
    }

    public function test_legacy_action_can_be_classified_without_canonical_label_or_global_semantic(): void
    {
        $action = PmAction::query()->create(['action_label' => 'AUS']);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION])
            ->assertSessionHasNoErrors();

        $fresh = $action->fresh();
        $this->assertSame($action->id, $fresh->id);
        $this->assertSame('AUS', $fresh->action_label);
        $this->assertSame(PmAction::CATEGORY_CONDITION, $fresh->category);
        $this->assertNull($fresh->semantic_code);

        $log = DB::table('user_activity_logs')->where('module_name', 'master_action')->where('action', 'update')->where('record_id', $action->id)->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('"category":"legacy_unclassified"', (string) $log->old_values);
        $this->assertStringContainsString('"category":"condition"', (string) $log->new_values);
        $this->assertStringContainsString('"semantic_code":null', (string) $log->new_values);
    }

    public function test_legacy_condition_classification_preserves_standard_membership_and_position(): void
    {
        $action = PmAction::query()->create(['action_label' => 'AUS']);
        $this->standard->actions()->attach($action->id, ['position' => 2]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('pm_checksheet_standard_actions', ['pm_checksheet_standard_id' => $this->standard->id, 'pm_action_id' => $action->id, 'position' => 2]);
        $this->assertSame(PmAction::CATEGORY_CONDITION, $action->fresh()->category);
        $this->assertNull($action->fresh()->semantic_code);
    }

    public function test_category_change_is_rejected_when_action_has_standard_membership(): void
    {
        $action = PmAction::query()->create(['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $this->standard->actions()->attach($action->id, ['position' => 1]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_CONDITION])
            ->assertSessionHasErrors('category');

        $this->assertSame(PmAction::CATEGORY_MAINTENANCE, $action->fresh()->category);
        $this->assertDatabaseHas('pm_checksheet_standard_actions', ['pm_checksheet_standard_id' => $this->standard->id, 'pm_action_id' => $action->id, 'position' => 1]);
    }

    public function test_unreferenced_action_can_change_between_condition_and_maintenance(): void
    {
        $action = PmAction::query()->create(['action_label' => 'BEBAS', 'category' => PmAction::CATEGORY_MAINTENANCE]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'BEBAS', 'category' => PmAction::CATEGORY_CONDITION])
            ->assertSessionHasNoErrors();

        $this->assertSame(PmAction::CATEGORY_CONDITION, $action->fresh()->category);
        $this->assertNull($action->fresh()->semantic_code);
    }

    public function test_deactivation_is_rejected_when_it_would_empty_an_active_action_standard(): void
    {
        $onlyAction = PmAction::query()->create(['action_label' => 'OK']);
        $this->standard->actions()->attach($onlyAction->id, ['position' => 1]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$onlyAction->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_error');

        $this->assertTrue($onlyAction->fresh()->is_active);
    }

    public function test_deactivation_is_allowed_when_other_active_option_remains(): void
    {
        $first = PmAction::query()->create(['action_label' => 'OK']);
        $second = PmAction::query()->create(['action_label' => 'REPAIR']);
        $this->standard->actions()->attach($first->id, ['position' => 1]);
        $this->standard->actions()->attach($second->id, ['position' => 2]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$second->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_success');

        $this->assertFalse($second->fresh()->is_active);
        $this->assertTrue($first->fresh()->is_active);
    }

    public function test_contextual_standard_blocks_deactivation_that_removes_ok_or_ng(): void
    {
        $ok = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $ng = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $this->standard->forceFill(['selection_mode' => 'contextual'])->save();
        $this->standard->actions()->sync([
            $ok->id => ['position' => 1, 'semantic_code' => 'ok'],
            $ng->id => ['position' => 2, 'semantic_code' => 'ng'],
        ]);

        // Menonaktifkan satu-satunya pemegang NG akan menyisakan kelompok tanpa
        // penilaian NG, sehingga Standard tersimpan tidak lagi valid.
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$ng->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_error');

        $this->assertTrue($ng->fresh()->is_active);
    }

    public function test_deactivation_cannot_hide_persisted_condition_group_with_no_active_condition_members(): void
    {
        $ok = PmAction::query()->create(['action_label' => 'STABIL-OLD', 'category' => PmAction::CATEGORY_CONDITION]);
        $ng = PmAction::query()->create(['action_label' => 'BERGETAR-OLD', 'category' => PmAction::CATEGORY_CONDITION, 'is_active' => false]);
        $maintenance = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $this->standard->forceFill(['selection_mode' => 'contextual'])->save();
        $this->standard->actions()->sync([
            $ok->id => ['position' => 1, 'semantic_code' => 'ok'],
            $ng->id => ['position' => 2, 'semantic_code' => 'ng'],
            $maintenance->id => ['position' => 3, 'semantic_code' => null],
        ]);

        // Kelompok Condition tersimpan tetap ada meski hanya OK yang aktif;
        // menonaktifkan OK akan menyisakan kelompok tanpa penilaian aktif.
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$ok->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_error');

        $this->assertTrue($ok->fresh()->is_active);
        $this->assertFalse($ng->fresh()->is_active);
        $this->assertTrue($maintenance->fresh()->is_active);
    }

    public function test_maintenance_only_contextual_standard_allows_deactivation_until_last_member(): void
    {
        $lubrikasi = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $repair = PmAction::query()->create(['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $this->standard->forceFill(['selection_mode' => 'contextual'])->save();
        $this->standard->actions()->sync([
            $lubrikasi->id => ['position' => 1, 'semantic_code' => null],
            $repair->id => ['position' => 2, 'semantic_code' => null],
        ]);

        // Tidak ada Condition, sehingga penonaktifan tidak boleh menuntut OK/NG.
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$repair->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_success');

        $this->assertFalse($repair->fresh()->is_active);

        // Anggota aktif terakhir tetap dilindungi agar membership tidak kosong.
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$lubrikasi->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_error');

        $this->assertTrue($lubrikasi->fresh()->is_active);
    }

    public function test_deactivating_maintenance_member_preserves_active_condition_group(): void
    {
        $ok = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $ng = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $maintenance = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $this->standard->forceFill(['selection_mode' => 'contextual'])->save();
        $this->standard->actions()->sync([
            $ok->id => ['position' => 1, 'semantic_code' => 'ok'],
            $ng->id => ['position' => 2, 'semantic_code' => 'ng'],
            $maintenance->id => ['position' => 3, 'semantic_code' => null],
        ]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$maintenance->id.'/nonaktifkan')
            ->assertSessionHas('flash_success');

        // Kelompok Condition tetap lengkap dan pivot tidak berubah nilainya.
        $this->assertFalse($maintenance->fresh()->is_active);
        $this->assertTrue($ok->fresh()->is_active);
        $this->assertTrue($ng->fresh()->is_active);
        $this->assertSame([
            1 => [$ok->id, 'ok'],
            2 => [$ng->id, 'ng'],
            3 => [$maintenance->id, null],
        ], DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $this->standard->id)
            ->orderBy('position')
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->position => [(int) $row->pm_action_id, $row->semantic_code]])
            ->all());
    }

    public function test_legacy_reclassification_cannot_invalidate_contextual_membership(): void
    {
        $legacy = PmAction::query()->create(['action_label' => 'LEGACY-OK']);
        $ng = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $this->standard->forceFill(['selection_mode' => 'contextual'])->save();
        $this->standard->actions()->sync([
            $legacy->id => ['position' => 1, 'semantic_code' => 'ok'],
            $ng->id => ['position' => 2, 'semantic_code' => 'ng'],
        ]);

        // Semantic OK tersimpan tidak sesuai bila Action diklasifikasikan
        // sebagai Maintenance, sehingga klasifikasi harus ditolak.
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$legacy->id, [
                'action_label' => 'LEGACY-OK',
                'category' => PmAction::CATEGORY_MAINTENANCE,
            ])
            ->assertSessionHasErrors('category');

        $this->assertSame(PmAction::CATEGORY_LEGACY, $legacy->fresh()->category);
        $this->assertSame('ok', DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $this->standard->id)
            ->where('pm_action_id', $legacy->id)
            ->value('semantic_code'));
    }

    public function test_preset_reference_blocks_action_deactivation(): void
    {
        $ok = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $preset = PmActionPreset::query()->create(['preset_name' => 'Preset Aktif', 'is_active' => true]);
        $preset->actions()->sync([$ok->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok']]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$ok->id.'/nonaktifkan')
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHas('flash_error');

        $this->assertTrue($ok->fresh()->is_active);
    }

    public function test_deactivation_of_unmapped_action_is_allowed_and_reactivation_restores_it(): void
    {
        $action = PmAction::query()->create(['action_label' => 'BEBAS']);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id.'/nonaktifkan')
            ->assertSessionHas('flash_success');
        $this->assertFalse($action->fresh()->is_active);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id.'/aktifkan')
            ->assertSessionHas('flash_success');
        $this->assertTrue($action->fresh()->is_active);
    }

    public function test_no_destructive_delete_route_is_registered(): void
    {
        $action = PmAction::query()->create(['action_label' => 'AMAN']);

        $this->actingAsPrime($this->admin)
            ->delete('/pm/master-checksheet/actions/'.$action->id)
            ->assertStatus(405);

        $this->assertDatabaseHas('pm_actions', ['id' => $action->id]);
    }

    public function test_backfill_dry_run_reports_plan_without_writing(): void
    {
        $before = $this->standard->getRawOriginal('action_options');

        $exitCode = Artisan::call('pm:backfill-master-actions');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"mode":"dry-run"', $output);
        $this->assertStringContainsString('"distinct_canonical_labels":2', $output);
        $this->assertStringContainsString('"planned_mappings":2', $output);
        $this->assertDatabaseCount('pm_actions', 0);
        $this->assertDatabaseCount('pm_checksheet_standard_actions', 0);
        $this->assertSame($before, $this->standard->fresh()->getRawOriginal('action_options'));
    }

    public function test_backfill_apply_is_idempotent_and_preserves_legacy_json(): void
    {
        DB::table('pm_checksheet_standards')->where('id', $this->standard->id)->update([
            'action_options' => json_encode(['  ok ', 'repair', 'OK']),
        ]);
        $before = PmChecksheetStandard::query()->whereKey($this->standard->id)->value('action_options');

        $this->assertSame(0, Artisan::call('pm:backfill-master-actions', ['--apply' => true]));
        $this->assertSame(2, PmAction::query()->count());
        $this->assertDatabaseHas('pm_checksheet_standard_actions', [
            'pm_checksheet_standard_id' => $this->standard->id,
            'pm_action_id' => PmAction::query()->where('action_label', 'OK')->value('id'),
            'position' => 1,
        ]);
        $this->assertDatabaseHas('pm_checksheet_standard_actions', [
            'pm_checksheet_standard_id' => $this->standard->id,
            'pm_action_id' => PmAction::query()->where('action_label', 'REPAIR')->value('id'),
            'position' => 2,
        ]);
        $this->assertSame($before, PmChecksheetStandard::query()->whereKey($this->standard->id)->value('action_options'));

        $this->assertSame(0, Artisan::call('pm:backfill-master-actions', ['--apply' => true]));
        $this->assertSame(2, PmAction::query()->count());
        $this->assertDatabaseCount('pm_checksheet_standard_actions', 2);
    }

    public function test_backfill_skips_contextual_condition_standards(): void
    {
        $this->standard->forceFill(['selection_mode' => 'contextual'])->save();
        $ok = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $ng = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $this->standard->actions()->sync([
            $ok->id => ['position' => 1, 'semantic_code' => 'ok'],
            $ng->id => ['position' => 2, 'semantic_code' => 'ng'],
        ]);
        $before = DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $this->standard->id)
            ->orderBy('position')
            ->get()
            ->toArray();

        $exitCode = Artisan::call('pm:backfill-master-actions', ['--apply' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"action_standards":0', Artisan::output());
        $this->assertEquals($before, DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $this->standard->id)
            ->orderBy('position')
            ->get()
            ->toArray());
    }

    public function test_backfill_rejects_malformed_standard_and_writes_nothing(): void
    {
        DB::table('pm_checksheet_standards')->where('id', $this->standard->id)->update([
            'action_options' => json_encode(['OK', '   ']),
        ]);

        $exitCode = Artisan::call('pm:backfill-master-actions', ['--apply' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('entri_kosong', $output);
        $this->assertDatabaseCount('pm_actions', 0);
        $this->assertDatabaseCount('pm_checksheet_standard_actions', 0);
    }

    public function test_create_accepts_condition_and_maintenance_without_global_semantic(): void
    {
        foreach ([PmAction::CATEGORY_CONDITION, PmAction::CATEGORY_MAINTENANCE] as $index => $category) {
            $this->actingAsPrime($this->admin)
                ->postJson('/pm/master-checksheet/actions', ['action_label' => 'ACTION '.$index, 'category' => $category])
                ->assertCreated()
                ->assertJson(['category' => $category, 'semantic_code' => null, 'is_active' => true]);
        }

        $this->assertDatabaseHas('pm_actions', ['action_label' => 'ACTION 0', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => null]);
        $this->assertDatabaseHas('pm_actions', ['action_label' => 'ACTION 1', 'category' => PmAction::CATEGORY_MAINTENANCE, 'semantic_code' => null]);
    }

    public function test_create_rejects_missing_invalid_category_and_invalid_label_types(): void
    {
        foreach ([
            [['action_label' => 'TANPA KATEGORI'], 'category'],
            [['action_label' => 'KATEGORI NULL', 'category' => null], 'category'],
            [['action_label' => 'KATEGORI INVALID', 'category' => 'invalid'], 'category'],
            [['action_label' => ['ARRAY'], 'category' => 'maintenance'], 'action_label'],
            [['action_label' => 123, 'category' => 'maintenance'], 'action_label'],
        ] as [$payload, $error]) {
            $this->actingAsPrime($this->admin)
                ->postJson('/pm/master-checksheet/actions', $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors($error);
        }

        foreach ([PmAction::CATEGORY_CONDITION, PmAction::CATEGORY_MAINTENANCE] as $category) {
            $this->actingAsPrime($this->admin)
                ->postJson('/pm/master-checksheet/actions', ['action_label' => 'DENGAN KODE '.$category, 'category' => $category, 'semantic_code' => 'ok'])
                ->assertStatus(422)
                ->assertJsonValidationErrors('semantic_code');
        }

        $this->assertDatabaseCount('pm_actions', 0);
    }

    public function test_create_accepts_explicit_null_global_semantic_for_inline_caller(): void
    {
        $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', ['action_label' => 'INLINE', 'category' => 'maintenance', 'semantic_code' => null])
            ->assertCreated()
            ->assertJson(['action_label' => 'INLINE', 'category' => 'maintenance', 'semantic_code' => null]);
    }

    public function test_create_allows_labels_that_were_previously_reserved(): void
    {
        $this->actingAsPrime($this->admin)
            ->postJson('/pm/master-checksheet/actions', ['action_label' => ' ok ', 'category' => PmAction::CATEGORY_MAINTENANCE])
            ->assertCreated()
            ->assertJson(['action_label' => 'OK', 'semantic_code' => null]);

        $this->assertDatabaseHas('pm_actions', ['action_label' => 'OK', 'category' => PmAction::CATEGORY_MAINTENANCE, 'semantic_code' => null]);
    }

    public function test_optional_seeder_adds_only_missing_sample_rows_without_global_semantics(): void
    {
        $inactiveOk = PmAction::query()->create(['action_label' => ' ok ', 'category' => PmAction::CATEGORY_CONDITION, 'is_active' => false]);
        app(PmConditionActionSeeder::class)->run();
        $before = DB::table('pm_actions')->orderBy('id')->get()->toArray();
        app(PmConditionActionSeeder::class)->run();

        $this->assertSame(2, PmAction::query()->count());
        $this->assertEquals($before, DB::table('pm_actions')->orderBy('id')->get()->toArray());
        $this->assertSame(' ok ', $inactiveOk->fresh()->action_label);
        $this->assertFalse($inactiveOk->fresh()->is_active);
        $this->assertDatabaseHas('pm_actions', ['action_label' => 'NG', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => null, 'is_active' => true]);
    }

    public function test_legacy_action_can_be_classified_as_maintenance_or_condition(): void
    {
        $maintenance = PmAction::query()->create(['action_label' => 'TINDAKAN LAMA']);
        $condition = PmAction::query()->create(['action_label' => 'AUS']);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$maintenance->id, ['action_label' => $maintenance->action_label, 'category' => PmAction::CATEGORY_MAINTENANCE])
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHasNoErrors();
        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$condition->id, ['action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION])
            ->assertRedirect('/pm/master-checksheet/actions')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('pm_actions', ['id' => $maintenance->id, 'category' => PmAction::CATEGORY_MAINTENANCE, 'semantic_code' => null]);
        $this->assertDatabaseHas('pm_actions', ['id' => $condition->id, 'action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION, 'semantic_code' => null]);
    }

    public function test_inactive_legacy_action_cannot_be_classified(): void
    {
        $action = PmAction::query()->create(['action_label' => 'AUS', 'is_active' => false]);

        $this->actingAsPrime($this->admin)
            ->patch('/pm/master-checksheet/actions/'.$action->id, ['action_label' => 'AUS', 'category' => PmAction::CATEGORY_CONDITION])
            ->assertSessionHasErrors('category');

        $this->assertSame(PmAction::CATEGORY_LEGACY, $action->fresh()->category);
        $this->assertFalse($action->fresh()->is_active);
    }

    public function test_create_rolls_back_action_when_audit_logging_fails(): void
    {
        $this->mock(ActivityLogService::class)
            ->shouldReceive('log')
            ->once()
            ->andThrow(new \RuntimeException('Audit gagal'));

        try {
            $this->withoutExceptionHandling()
                ->actingAsPrime($this->admin)
                ->postJson('/pm/master-checksheet/actions', ['action_label' => 'ROLLBACK', 'category' => 'maintenance']);
            $this->fail('Kegagalan audit seharusnya membatalkan pembuatan Action.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit gagal', $exception->getMessage());
        }

        $this->assertDatabaseMissing('pm_actions', ['action_label' => 'ROLLBACK']);
        $this->assertDatabaseCount('user_activity_logs', 0);
    }
}
