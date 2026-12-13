<?php

namespace Tests\Feature\Feature\Master;

use App\Http\Requests\Master\UpdatePmChecksheetVueCandidateRequest;
use App\Models\Location;
use App\Models\Machine;
use App\Models\PmAction;
use App\Models\PmActionPreset;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmChecksheetStandard;
use App\Models\PmExecution;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use App\Services\Master\PmChecksheetService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MasterPmChecksheetVueCandidateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pm.executor_v2_enabled' => true, 'pm.review_v2_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_can_open_candidate_create_page_and_operator_is_denied(): void
    {
        $admin = $this->createUser('admin');
        $operator = $this->createUser('operator');

        $this->actingAsPrime($admin)
            ->get(route('master-checksheet.vue-candidate.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Form')
                ->where('isEdit', false));

        $this->actingAsPrime($operator)
            ->get(route('master-checksheet.vue-candidate.create'))
            ->assertRedirect('/403');
    }

    public function test_operator_cannot_update_candidate_checksheet(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $operator = $this->createUser('operator');
        $machine = $this->createMachine();
        [$checksheet] = $this->createChecksheetWithSchedule($machine);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);

        $this->actingAsPrime($operator)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Operator must not update',
                'description' => 'Forbidden candidate update',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect('/403');

        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame(1, PmChecksheetMachine::query()->count());
        $this->assertSame(1, PmSchedule::query()->count());
    }

    public function test_invalid_candidate_create_redirects_to_candidate_and_retains_input(): void
    {
        $admin = $this->createUser('admin');

        $this->followingRedirects()
            ->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.create'))
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'candidate-invalid',
                'checksheet_name' => '',
                'description' => 'retained candidate create input',
                'is_active' => '0',
                'wizard_payload' => '{}',
            ])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Form')
                ->where('checksheet.checksheet_code', 'candidate-invalid')
                ->where('checksheet.checksheet_name', '')
                ->where('checksheet.description', 'retained candidate create input')
                ->where('checksheet.is_active', false));
    }

    public function test_invalid_candidate_update_redirects_to_candidate_edit_and_retains_input(): void
    {
        $admin = $this->createUser('admin');
        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'CANDIDATE-UPDATE',
            'checksheet_name' => 'Existing candidate checksheet',
            'is_active' => true,
            'assignment_history_known' => true,
        ]);

        $this->followingRedirects()
            ->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => 'CANDIDATE-UPDATE',
                'checksheet_name' => '',
                'description' => 'retained candidate update input',
                'wizard_payload' => '{}',
            ])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Form')
                ->where('checksheet.checksheet_code', 'CANDIDATE-UPDATE')
                ->where('checksheet.checksheet_name', '')
                ->where('checksheet.description', 'retained candidate update input')
                ->where('checksheet.is_active', true));
    }

    public function test_candidate_action_ids_and_selection_mode_persist_on_nested_create_and_edit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $firstAction = PmAction::query()->create(['action_label' => 'CHECK CANDIDATE A', 'is_active' => true]);
        $secondAction = PmAction::query()->create(['action_label' => 'CHECK CANDIDATE B', 'is_active' => true]);
        $payload = $this->validPayload($machine, [$firstAction->id, $secondAction->id]);

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-ACTION',
                'checksheet_name' => 'Candidate action checksheet',
                'description' => 'Nested action create',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-ACTION')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Check candidate state')->firstOrFail();
        $this->assertSame('multiple', $standard->selection_mode);
        $this->assertSame([
            1 => $firstAction->id,
            2 => $secondAction->id,
        ], DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $standard->id)
            ->orderBy('position')
            ->pluck('pm_action_id', 'position')
            ->all());

        $this->actingAsPrime($admin)
            ->get(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Form')
                ->where('actions.0.id', $firstAction->id)
                ->where('actions.1.id', $secondAction->id)
                ->where('payload.standards.'.$standard->pm_checksheet_part_id.'.0.action_ids', [$firstAction->id, $secondAction->id])
                ->where('payload.standards.'.$standard->pm_checksheet_part_id.'.0.selection_mode', 'multiple'));

        $payload['standards']['candidate-part'][0]['action_ids'] = [(string) $secondAction->id, (string) $firstAction->id];
        $payload['standards']['candidate-part'][0]['selection_mode'] = 'single';

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Candidate action checksheet revised',
                'description' => 'Nested action edit',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect();

        $this->assertSame('single', $standard->fresh()->selection_mode);
        $this->assertSame([
            1 => $secondAction->id,
            2 => $firstAction->id,
        ], DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $standard->id)
            ->orderBy('position')
            ->pluck('pm_action_id', 'position')
            ->all());
    }

    /**
     * Slice 1: penilaian Condition milik Standard, bukan label Action. Standard
     * pertama memakai OK untuk STABIL, Standard kedua membaliknya menjadi NG.
     */
    public function test_candidate_contextual_condition_membership_round_trips_and_reopens_by_standard_id(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $preset = PmActionPreset::query()->create(['preset_name' => 'Getaran Pompa', 'is_active' => true]);
        $preset->actions()->sync([
            $stabil->id => ['category' => 'condition', 'position' => 1, 'semantic_code' => 'ok'],
            $bergetar->id => ['category' => 'condition', 'position' => 2, 'semantic_code' => 'ng'],
        ]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
        ]);

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-CONTEXT',
                'checksheet_name' => 'Contextual condition checksheet',
                'description' => 'Condition slice one',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-CONTEXT')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Kondisi Pompa')->firstOrFail();
        $this->assertSame('contextual', $standard->selection_mode);
        $this->assertSame([
            1 => [$stabil->id, 'ok'],
            2 => [$bergetar->id, 'ng'],
        ], DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $standard->id)
            ->orderBy('position')
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->position => [(int) $row->pm_action_id, $row->semantic_code]])
            ->all());

        $this->actingAsPrime($admin)
            ->get(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Checksheet/Form')
                ->where('payload.standards.'.$standard->pm_checksheet_part_id.'.0.id', $standard->id)
                ->where('payload.standards.'.$standard->pm_checksheet_part_id.'.0.selection_mode', 'contextual')
                ->where('payload.standards.'.$standard->pm_checksheet_part_id.'.0.action_members.0.semantic_code', 'ok')
                ->where('payload.standards.'.$standard->pm_checksheet_part_id.'.0.action_members.1.semantic_code', 'ng'));

        // Rename + pembalikan penilaian harus mempertahankan ID Standard dan
        // tidak mengubah pivot Preset asal.
        $payload['standards']['candidate-part'][0]['id'] = $standard->id;
        $payload['standards']['candidate-part'][0]['name'] = 'Kondisi Pompa Revisi';
        $payload['standards']['candidate-part'][0]['action_members'] = [
            ['id' => $stabil->id, 'semantic_code' => 'ng'],
            ['id' => $bergetar->id, 'semantic_code' => 'ok'],
        ];

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => $checksheet->checksheet_name,
                'description' => $checksheet->description,
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect();

        $this->assertSame(1, PmChecksheetStandard::query()->count());
        $this->assertSame($standard->id, PmChecksheetStandard::query()->where('standard_name', 'Kondisi Pompa Revisi')->value('id'));
        $this->assertSame([
            1 => [$stabil->id, 'ng'],
            2 => [$bergetar->id, 'ok'],
        ], DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $standard->id)
            ->orderBy('position')
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->position => [(int) $row->pm_action_id, $row->semantic_code]])
            ->all());
        $this->assertSame('ok', $preset->actions()->where('pm_actions.id', $stabil->id)->firstOrFail()->pivot->semantic_code);
    }

    public function test_new_contextual_standard_requires_executor_and_review_for_every_flag_combination(): void
    {
        $this->travelTo(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $ok = PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION]);
        $ng = PmAction::query()->create(['action_label' => 'RUSAK', 'category' => PmAction::CATEGORY_CONDITION]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $ok->id, 'semantic_code' => 'ok'],
            ['id' => $ng->id, 'semantic_code' => 'ng'],
        ]);

        foreach ([[false, false], [false, true], [true, false], [true, true]] as [$executor, $review]) {
            config(['pm.executor_v2_enabled' => $executor, 'pm.review_v2_enabled' => $review]);
            $response = $this->actingAsPrime($admin)->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CONTEXT-FLAGS',
                'checksheet_name' => 'Context flags',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);

            if ($executor && $review) {
                $response->assertSessionHasNoErrors();
                $this->assertDatabaseHas('pm_checksheets', ['checksheet_code' => 'CONTEXT-FLAGS']);
            } else {
                $response->assertSessionHasErrors('wizard_payload.standards');
                $this->assertDatabaseMissing('pm_checksheets', ['checksheet_code' => 'CONTEXT-FLAGS']);
            }
        }
    }

    public function test_existing_contextual_standard_remains_editable_when_flags_are_disabled(): void
    {
        $this->travelTo(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $ok = PmAction::query()->create(['action_label' => 'NORMAL', 'category' => PmAction::CATEGORY_CONDITION]);
        $ng = PmAction::query()->create(['action_label' => 'RUSAK', 'category' => PmAction::CATEGORY_CONDITION]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $ok->id, 'semantic_code' => 'ok'],
            ['id' => $ng->id, 'semantic_code' => 'ng'],
        ]);

        $this->actingAsPrime($admin)->post(route('master-checksheet.vue-candidate.store'), [
            'checksheet_code' => 'CONTEXT-EXISTING',
            'checksheet_name' => 'Existing contextual',
            'is_active' => '1',
            'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ])->assertSessionHasNoErrors();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'CONTEXT-EXISTING')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Kondisi Pompa')->firstOrFail();
        $payload['standards']['candidate-part'][0]['id'] = $standard->id;
        config(['pm.executor_v2_enabled' => false, 'pm.review_v2_enabled' => false]);

        $this->actingAsPrime($admin)->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
            'checksheet_code' => $checksheet->checksheet_code,
            'checksheet_name' => 'Existing contextual updated',
            'is_active' => '1',
            'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ])->assertSessionHasNoErrors();

        $this->assertSame('contextual', $standard->fresh()->selection_mode);
        $this->assertSame(2, $standard->actions()->count());

        $newStandard = $payload['standards']['candidate-part'][0];
        unset($newStandard['id']);
        $newStandard['name'] = 'Kondisi Baru';
        $payload['standards']['candidate-part'][] = $newStandard;
        $this->actingAsPrime($admin)->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
            'checksheet_code' => $checksheet->checksheet_code,
            'checksheet_name' => 'Must not be saved',
            'is_active' => '1',
            'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ])->assertSessionHasErrors('wizard_payload.standards');

        $this->assertDatabaseMissing('pm_checksheet_standards', ['standard_name' => 'Kondisi Baru']);
        $this->assertSame('Existing contextual updated', $checksheet->fresh()->checksheet_name);
        $this->assertSame(2, $standard->fresh()->actions()->count());
    }

    public function test_candidate_contextual_membership_is_rejected_incompletely_and_atomically(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $maintenance = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);

        $cases = [
            'missing-ng' => [['id' => $stabil->id, 'semantic_code' => 'ok'], ['id' => $bergetar->id, 'semantic_code' => 'ok']],
            'missing-ok' => [['id' => $stabil->id, 'semantic_code' => 'ng'], ['id' => $bergetar->id, 'semantic_code' => 'ng']],
            'duplicate' => [['id' => $stabil->id, 'semantic_code' => 'ok'], ['id' => $stabil->id, 'semantic_code' => 'ng']],
            'maintenance' => [['id' => $stabil->id, 'semantic_code' => 'ok'], ['id' => $maintenance->id, 'semantic_code' => null]],
            'inactive' => [['id' => $stabil->id, 'semantic_code' => 'ok'], ['id' => PmAction::query()->create(['action_label' => 'INACTIVE', 'category' => PmAction::CATEGORY_CONDITION, 'is_active' => false])->id, 'semantic_code' => 'ng']],
            'malformed' => [['id' => $stabil->id, 'semantic_code' => 'ok'], ['id' => $bergetar->id, 'semantic_code' => 'unexpected']],
        ];

        foreach ($cases as $case => $members) {
            $response = $this->actingAsPrime($admin)
                ->post(route('master-checksheet.vue-candidate.store'), [
                    'checksheet_code' => 'CANDIDATE-REJECT-'.$case,
                    'checksheet_name' => 'Rejected '.$case,
                    'description' => 'Invalid membership',
                    'is_active' => '1',
                    'wizard_payload' => json_encode($this->contextualPayload($machine, $members), JSON_THROW_ON_ERROR),
                ]);
            $response->assertSessionHasErrors('wizard_payload.standards');
        }

        $this->assertDatabaseCount('pm_checksheets', 0);
        $this->assertDatabaseCount('pm_checksheet_standards', 0);
        $this->assertDatabaseCount('pm_checksheet_standard_actions', 0);
    }

    public function test_candidate_rejects_contextual_mode_without_members_or_with_legacy_fields(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $validMembers = [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
        ];
        $craftedRows = [
            'tanpa-anggota' => ['selection_mode' => 'contextual'],
            'dengan-action-ids' => ['selection_mode' => 'contextual', 'action_members' => $validMembers, 'action_ids' => [(string) $stabil->id]],
            'dengan-action-options' => ['selection_mode' => 'contextual', 'action_members' => $validMembers, 'action_options' => ['STABIL']],
            'tanpa-anggota-dengan-action-ids' => ['selection_mode' => 'contextual', 'action_ids' => [(string) $stabil->id, (string) $bergetar->id]],
        ];

        foreach ($craftedRows as $case => $fields) {
            $payload = $this->contextualPayload($machine, $validMembers);
            $standard = $payload['standards']['candidate-part'][0];
            unset($standard['action_members']);
            $payload['standards']['candidate-part'][0] = [...$standard, ...$fields];

            $this->actingAsPrime($admin)
                ->post(route('master-checksheet.vue-candidate.store'), [
                    'checksheet_code' => 'CANDIDATE-CRAFTED-'.$case,
                    'checksheet_name' => 'Crafted '.$case,
                    'description' => 'Crafted contextual membership',
                    'is_active' => '1',
                    'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                ])
                ->assertSessionHasErrors('wizard_payload.standards');
        }

        $this->assertDatabaseCount('pm_checksheets', 0);
        $this->assertDatabaseCount('pm_checksheet_standards', 0);
        $this->assertDatabaseCount('pm_checksheet_standard_actions', 0);
    }

    public function test_candidate_rejects_repeated_standard_ids_including_digit_strings(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $members = [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
        ];
        $payload = $this->contextualPayload($machine, $members);

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-DUPLICATE-ID',
                'checksheet_name' => 'Contextual condition checksheet',
                'description' => 'Duplicate identity',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-DUPLICATE-ID')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Kondisi Pompa')->firstOrFail();
        $firstRow = [...$payload['standards']['candidate-part'][0], 'id' => $standard->id];
        $secondRow = [...$payload['standards']['candidate-part'][0], 'id' => (string) $standard->id, 'name' => 'Kondisi Pompa Duplikat'];

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Repeated identity attempt',
                'is_active' => '1',
                'wizard_payload' => json_encode([
                    ...$payload,
                    'standards' => ['candidate-part' => [$firstRow, $secondRow]],
                ], JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasErrors('wizard_payload.standards');

        $this->assertSame('Contextual condition checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame('Kondisi Pompa', $standard->fresh()->standard_name);
        $this->assertSame(1, PmChecksheetStandard::query()->count());
        $this->assertSame([
            1 => [$stabil->id, 'ok'],
            2 => [$bergetar->id, 'ng'],
        ], $this->membershipOf($standard->id));
    }

    public function test_candidate_rejects_foreign_standard_ids_but_allows_multiple_new_standards(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $members = [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
        ];
        $payload = $this->contextualPayload($machine, $members);

        foreach (['CANDIDATE-OWNER', 'CANDIDATE-FOREIGN'] as $code) {
            $this->actingAsPrime($admin)
                ->post(route('master-checksheet.vue-candidate.store'), [
                    'checksheet_code' => $code,
                    'checksheet_name' => 'Contextual '.$code,
                    'is_active' => '1',
                    'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                ])
                ->assertSessionHasNoErrors()
                ->assertRedirect();
        }

        $ownerChecksheet = PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-OWNER')->firstOrFail();
        $ownerStandard = PmChecksheetStandard::query()->where('standard_name', 'Kondisi Pompa')->firstOrFail();
        $foreignStandard = PmChecksheetStandard::query()
            ->whereKeyNot($ownerStandard->id)
            ->where('standard_name', 'Kondisi Pompa')
            ->firstOrFail();
        $foreignRow = [...$payload['standards']['candidate-part'][0], 'id' => $foreignStandard->id, 'name' => 'Kondisi Pompa'];

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $ownerChecksheet->id), [
                'checksheet_code' => $ownerChecksheet->checksheet_code,
                'checksheet_name' => 'Foreign identity attempt',
                'is_active' => '1',
                'wizard_payload' => json_encode([
                    ...$payload,
                    'standards' => ['candidate-part' => [$foreignRow]],
                ], JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasErrors('wizard_payload.standards');

        $this->assertSame('Contextual CANDIDATE-OWNER', $ownerChecksheet->fresh()->checksheet_name);
        $this->assertSame([
            1 => [$stabil->id, 'ok'],
            2 => [$bergetar->id, 'ng'],
        ], $this->membershipOf($ownerStandard->id));

        $existingRow = [...$payload['standards']['candidate-part'][0], 'id' => $ownerStandard->id];
        $newRow = [
            'name' => 'Kondisi Pompa Tambahan',
            'input_type' => 'action',
            'selection_mode' => 'contextual',
            'action_members' => $members,
            'is_required' => true,
            'is_active' => true,
        ];

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $ownerChecksheet->id), [
                'checksheet_code' => $ownerChecksheet->checksheet_code,
                'checksheet_name' => 'Multiple new standards',
                'is_active' => '1',
                'wizard_payload' => json_encode([
                    ...$payload,
                    'standards' => ['candidate-part' => [$existingRow, $newRow]],
                ], JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(3, PmChecksheetStandard::query()->count());
        $this->assertSame(2, PmChecksheetStandard::query()->where('pm_checksheet_part_id', $ownerStandard->pm_checksheet_part_id)->count());
    }

    public function test_legacy_routes_cannot_overwrite_contextual_standard_membership(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $members = [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
        ];

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-LEGACY-GUARD',
                'checksheet_name' => 'Contextual condition checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($this->contextualPayload($machine, $members), JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-LEGACY-GUARD')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Kondisi Pompa')->firstOrFail();
        $legacyPayload = [
            'selected_machine_ids' => [$machine->id],
            'parts' => [(string) $machine->id => [['id' => 'candidate-part', 'name' => 'Candidate motor', 'description' => 'Legacy part']]],
            'standards' => ['candidate-part' => [[
                'name' => 'Kondisi Pompa',
                'input_type' => 'action',
                'action_options' => [],
                'action_ids' => [$stabil->id, $bergetar->id],
                'is_required' => true,
                'is_active' => true,
            ]]],
            'schedule' => ['frequency_type' => 'daily', 'weekly_days' => [], 'monthly_day' => null, 'operational_from' => '2026-05-21'],
        ];

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Legacy overwrite attempt',
                'is_active' => '1',
                'wizard_payload' => json_encode($legacyPayload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasErrors('wizard_payload.standards');

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Candidate legacy attempt',
                'is_active' => '1',
                'wizard_payload' => json_encode($legacyPayload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasErrors('wizard_payload.standards');

        $this->assertSame('Contextual condition checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame('contextual', $standard->fresh()->selection_mode);
        $this->assertSame(1, PmChecksheetStandard::query()->count());
        $this->assertSame([
            1 => [$stabil->id, 'ok'],
            2 => [$bergetar->id, 'ng'],
        ], $this->membershipOf($standard->id));
    }

    public function test_legacy_update_remains_functional_without_contextual_standards(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $action = PmAction::query()->create(['action_label' => 'CHECK LEGACY', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $payload = $this->validPayload($machine, [$action->id]);

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-LEGACY-WORKFLOW',
                'checksheet_name' => 'Legacy workflow checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-LEGACY-WORKFLOW')->firstOrFail();

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Legacy workflow revised',
                'description' => 'Legacy update',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('Legacy workflow revised', $checksheet->fresh()->checksheet_name);
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Check candidate state')->firstOrFail();
        $this->assertSame('multiple', $standard->selection_mode);
        $this->assertSame([1 => [$action->id, null]], $this->membershipOf($standard->id));
    }

    public function test_contextual_update_retains_inactive_member_with_unchanged_semantics(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $standard, $stabil, $bergetar, $rusak] = $this->checksheetWithDeactivatedConditionMember($admin, $machine);
        $members = [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
            ['id' => $rusak->id, 'semantic_code' => 'ng'],
        ];

        $payload = $this->contextualPayload($machine, $members);
        $payload['standards']['candidate-part'][0]['id'] = $standard->id;
        $payload['standards']['candidate-part'][0]['name'] = 'Kondisi Pompa Nonaktif';

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => $checksheet->checksheet_name,
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('Kondisi Pompa Nonaktif', $standard->fresh()->standard_name);
        $this->assertSame([
            1 => [$stabil->id, 'ok'],
            2 => [$bergetar->id, 'ng'],
            3 => [$rusak->id, 'ng'],
        ], $this->membershipOf($standard->id));

        $removalPayload = $this->contextualPayload($machine, [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
        ]);
        $removalPayload['standards']['candidate-part'][0]['id'] = $standard->id;
        $removalPayload['standards']['candidate-part'][0]['name'] = 'Kondisi Pompa Nonaktif';

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => $checksheet->checksheet_name,
                'is_active' => '1',
                'wizard_payload' => json_encode($removalPayload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame([
            1 => [$stabil->id, 'ok'],
            2 => [$bergetar->id, 'ng'],
        ], $this->membershipOf($standard->id));
    }

    public function test_contextual_update_rejects_new_or_reassigned_inactive_membership(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $standard, $stabil, $bergetar, $rusak] = $this->checksheetWithDeactivatedConditionMember($admin, $machine);
        $lain = PmAction::query()->create(['action_label' => 'LAIN', 'category' => PmAction::CATEGORY_CONDITION, 'is_active' => false]);
        $expectedMembership = [
            1 => [$stabil->id, 'ok'],
            2 => [$bergetar->id, 'ng'],
            3 => [$rusak->id, 'ng'],
        ];
        $cases = [
            'reassign-inactive' => [
                ['id' => $stabil->id, 'semantic_code' => 'ok'],
                ['id' => $bergetar->id, 'semantic_code' => 'ng'],
                ['id' => $rusak->id, 'semantic_code' => 'ok'],
            ],
            'add-inactive' => [
                ['id' => $stabil->id, 'semantic_code' => 'ok'],
                ['id' => $bergetar->id, 'semantic_code' => 'ng'],
                ['id' => $rusak->id, 'semantic_code' => 'ng'],
                ['id' => $lain->id, 'semantic_code' => 'ok'],
            ],
            'missing-active-ng' => [
                ['id' => $stabil->id, 'semantic_code' => 'ok'],
                ['id' => $rusak->id, 'semantic_code' => 'ng'],
            ],
        ];

        foreach ($cases as $case => $members) {
            $payload = $this->contextualPayload($machine, $members);
            $payload['standards']['candidate-part'][0]['id'] = $standard->id;
            $payload['standards']['candidate-part'][0]['name'] = 'Kondisi Pompa '.$case;

            $this->actingAsPrime($admin)
                ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                    'checksheet_code' => $checksheet->checksheet_code,
                    'checksheet_name' => 'Rejected '.$case,
                    'is_active' => '1',
                    'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                ])
                ->assertSessionHasErrors('wizard_payload.standards');

            $this->assertSame('Contextual condition checksheet', $checksheet->fresh()->checksheet_name);
            $this->assertSame('Kondisi Pompa', $standard->fresh()->standard_name);
            $this->assertSame($expectedMembership, $this->membershipOf($standard->id));
        }
    }

    public function test_maintenance_only_contextual_standard_saves_without_condition_semantics(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $lubrikasi = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $repair = PmAction::query()->create(['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $lubrikasi->id, 'semantic_code' => null],
            ['id' => $repair->id, 'semantic_code' => null],
        ]);
        $payload['standards']['candidate-part'][0]['name'] = 'Tindakan Pompa';

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-MAINTENANCE-ONLY',
                'checksheet_name' => 'Maintenance only checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $standard = PmChecksheetStandard::query()->where('standard_name', 'Tindakan Pompa')->firstOrFail();
        $this->assertSame('contextual', $standard->selection_mode);
        // Maintenance selalu tanpa penilaian; tidak ada tuntutan OK/NG.
        $this->assertSame([
            1 => [$lubrikasi->id, null],
            2 => [$repair->id, null],
        ], $this->membershipOf($standard->id));
    }

    public function test_maintenance_only_contextual_standard_rejects_inactive_members_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $first = PmAction::query()->create(['action_label' => 'LUBRIKASI-OLD', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $second = PmAction::query()->create(['action_label' => 'REPAIR-OLD', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $first->id, 'semantic_code' => null],
            ['id' => $second->id, 'semantic_code' => null],
        ]);
        $payload['standards']['candidate-part'][0]['name'] = 'Semua Action nonaktif';

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'EXISTING-CONTEXTUAL',
                'checksheet_name' => 'Existing checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'EXISTING-CONTEXTUAL')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Semua Action nonaktif')->firstOrFail();
        // Fixture historis: kedua anggota sudah nonaktif sebelum update ini.
        $first->forceFill(['is_active' => false])->save();
        $second->forceFill(['is_active' => false])->save();
        $payload['standards']['candidate-part'][0]['id'] = $standard->id;

        $this->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => $checksheet->checksheet_name,
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasErrors([
                'wizard_payload.standards' => 'Standard pada part Candidate motor wajib memiliki minimal satu Master Action aktif.',
            ]);

        $this->assertSame([
            1 => [$first->id, null],
            2 => [$second->id, null],
        ], $this->membershipOf($standard->id));
    }

    public function test_maintenance_only_contextual_standard_retains_inactive_member_with_active_membership(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $kept = PmAction::query()->create(['action_label' => 'LUBRIKASI-OLD', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $active = PmAction::query()->create(['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $kept->id, 'semantic_code' => null],
            ['id' => $active->id, 'semantic_code' => null],
        ]);
        $payload['standards']['candidate-part'][0]['name'] = 'Maintenance campuran';

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'EXISTING-CONTEXTUAL-VALID',
                'checksheet_name' => 'Existing checksheet valid',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'EXISTING-CONTEXTUAL-VALID')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Maintenance campuran')->firstOrFail();
        // Fixture historis: satu anggota nonaktif dipertahankan apa adanya.
        $kept->forceFill(['is_active' => false])->save();
        $payload['standards']['candidate-part'][0]['id'] = $standard->id;

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => $checksheet->checksheet_name,
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame([
            1 => [$kept->id, null],
            2 => [$active->id, null],
        ], $this->membershipOf($standard->id));
    }

    public function test_transaction_rejects_all_members_becoming_inactive_after_request_validation(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $lubrikasi = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $repair = PmAction::query()->create(['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $lubrikasi->id, 'semantic_code' => null],
            ['id' => $repair->id, 'semantic_code' => null],
        ]);
        $payload['standards']['candidate-part'][0]['name'] = 'Maintenance race';

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'MAINTENANCE-RACE',
                'checksheet_name' => 'Maintenance race checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'MAINTENANCE-RACE')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Maintenance race')->firstOrFail();
        $payload['standards']['candidate-part'][0]['id'] = $standard->id;
        $activityChanged = false;
        DB::listen(function ($query) use ($lubrikasi, $repair, &$activityChanged): void {
            if (! $activityChanged
                && str_contains(strtolower($query->sql), 'from "pm_actions"')
                && in_array($lubrikasi->id, $query->bindings, true)
                && in_array($repair->id, $query->bindings, true)
            ) {
                $activityChanged = true;
                DB::table('pm_actions')->whereIn('id', [$lubrikasi->id, $repair->id])->update(['is_active' => false]);
            }
        });

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => $checksheet->checksheet_name,
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasErrors('wizard_payload.standards');

        $this->assertTrue($activityChanged);
        $this->assertSame([
            1 => [$lubrikasi->id, null],
            2 => [$repair->id, null],
        ], $this->membershipOf($standard->id));
    }

    public function test_service_transaction_guard_rejects_all_inactive_members_without_request_layer(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $lubrikasi = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $repair = PmAction::query()->create(['action_label' => 'REPAIR', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $lubrikasi->id, 'semantic_code' => null],
            ['id' => $repair->id, 'semantic_code' => null],
        ]);
        $payload['standards']['candidate-part'][0]['name'] = 'Maintenance service guard';

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'MAINTENANCE-SERVICE-GUARD',
                'checksheet_name' => 'Service guard checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'MAINTENANCE-SERVICE-GUARD')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Maintenance service guard')->firstOrFail();
        $lubrikasi->forceFill(['is_active' => false])->save();
        $repair->forceFill(['is_active' => false])->save();
        $payload['standards']['candidate-part'][0]['id'] = $standard->id;
        $servicePayload = $payload + [
            'checksheet_code' => $checksheet->checksheet_code,
            'checksheet_name' => $checksheet->checksheet_name,
            'description' => null,
            'is_active' => true,
        ];
        $request = UpdatePmChecksheetVueCandidateRequest::create('/pm/master-checksheet/'.$checksheet->id, 'PUT', $servicePayload);
        $request->setUserResolver(fn () => $admin);
        $thrown = null;

        try {
            app(PmChecksheetService::class)->update($request, $checksheet, $servicePayload);
        } catch (ValidationException $exception) {
            $thrown = $exception;
        }

        $this->assertNotNull($thrown);
        $this->assertSame(
            ['Standard contextual wajib memiliki minimal satu Master Action aktif.'],
            $thrown->errors()['wizard_payload.standards'] ?? null,
        );
        // Transaction rollback mempertahankan pivot yang sudah ada.
        $this->assertSame([
            1 => [$lubrikasi->id, null],
            2 => [$repair->id, null],
        ], $this->membershipOf($standard->id));
    }

    public function test_mixed_contextual_standard_saves_condition_and_maintenance_members(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $lubrikasi = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $payload = $this->contextualPayload($machine, [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $lubrikasi->id, 'semantic_code' => null],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
        ]);
        $payload['standards']['candidate-part'][0]['name'] = 'Kondisi dan Tindakan';

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-MIXED',
                'checksheet_name' => 'Mixed contextual checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $standard = PmChecksheetStandard::query()->where('standard_name', 'Kondisi dan Tindakan')->firstOrFail();
        // Urutan lintas kategori dipertahankan sesuai pivot yang tersimpan.
        $this->assertSame([
            1 => [$stabil->id, 'ok'],
            2 => [$lubrikasi->id, null],
            3 => [$bergetar->id, 'ng'],
        ], $this->membershipOf($standard->id));
    }

    public function test_contextual_membership_rejects_invalid_semantics_and_legacy_actions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $lubrikasi = PmAction::query()->create(['action_label' => 'LUBRIKASI', 'category' => PmAction::CATEGORY_MAINTENANCE]);
        $legacy = PmAction::query()->create(['action_label' => 'LEGACY-LAMA']);
        $cases = [
            'condition-without-semantic' => [
                ['id' => $stabil->id, 'semantic_code' => null],
                ['id' => $bergetar->id, 'semantic_code' => 'ng'],
            ],
            'maintenance-with-semantic' => [
                ['id' => $stabil->id, 'semantic_code' => 'ok'],
                ['id' => $bergetar->id, 'semantic_code' => 'ng'],
                ['id' => $lubrikasi->id, 'semantic_code' => 'ok'],
            ],
            'legacy-member' => [
                ['id' => $stabil->id, 'semantic_code' => 'ok'],
                ['id' => $bergetar->id, 'semantic_code' => 'ng'],
                ['id' => $legacy->id, 'semantic_code' => null],
            ],
        ];

        foreach ($cases as $case => $members) {
            $code = 'CANDIDATE-'.mb_strtoupper($case);
            $payload = $this->contextualPayload($machine, $members);
            $payload['standards']['candidate-part'][0]['name'] = 'Tolak '.$case;

            $this->actingAsPrime($admin)
                ->from(route('master-checksheet.vue-candidate.create'))
                ->post(route('master-checksheet.vue-candidate.store'), [
                    'checksheet_code' => $code,
                    'checksheet_name' => 'Rejected '.$case,
                    'is_active' => '1',
                    'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                ])
                ->assertSessionHasErrors('wizard_payload.standards');

            $this->assertFalse(PmChecksheet::query()->where('checksheet_code', $code)->exists());
            $this->assertSame(0, PmChecksheetStandard::query()->where('standard_name', 'Tolak '.$case)->count());
        }
    }

    public function test_numeric_standard_keeps_zero_precision_and_inclusive_boundaries(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-20 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $payload = [
            'selected_machine_ids' => [$machine->id],
            'parts' => [(string) $machine->id => [
                ['id' => 'numeric-part', 'name' => 'Numeric part', 'description' => 'Batas inklusif'],
            ]],
            'standards' => ['numeric-part' => [
                ['name' => 'Range nol', 'input_type' => 'range', 'min_value' => 0, 'max_value' => 0, 'unit' => 'bar', 'is_required' => true, 'is_active' => true],
                ['name' => 'Range desimal', 'input_type' => 'range', 'min_value' => '2.50', 'max_value' => '5.00', 'unit' => 'bar', 'is_required' => true, 'is_active' => true],
                ['name' => 'Target nol', 'input_type' => 'number', 'target_value' => 0, 'unit' => 'bar', 'is_required' => true, 'is_active' => true],
            ]],
            'schedule' => ['frequency_type' => 'daily', 'weekly_days' => [], 'monthly_day' => null, 'operational_from' => '2026-05-21'],
        ];

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-NUMERIC',
                'checksheet_name' => 'Numeric boundaries checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $standards = PmChecksheetStandard::query()
            ->whereIn('standard_name', ['Range nol', 'Range desimal', 'Target nol'])
            ->get()
            ->keyBy('standard_name');
        $this->assertEquals(0.0, (float) $standards['Range nol']->min_value);
        $this->assertEquals(0.0, (float) $standards['Range nol']->max_value);
        $this->assertEquals(2.5, (float) $standards['Range desimal']->min_value);
        $this->assertEquals(5.0, (float) $standards['Range desimal']->max_value);
        $this->assertEquals(0.0, (float) $standards['Target nol']->target_value);
        $this->assertSame('bar', $standards['Range desimal']->unit);

        // Batas minimum di atas maksimum tetap ditolak dan tidak menyimpan data.
        $payload['standards']['numeric-part'][0]['min_value'] = '5.01';
        $payload['standards']['numeric-part'][0]['max_value'] = '5.00';
        $payload['standards']['numeric-part'][0]['name'] = 'Range tidak valid';
        $payload['standards']['numeric-part'] = [$payload['standards']['numeric-part'][0]];

        $this->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.create'))
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-NUMERIC-INVALID',
                'checksheet_name' => 'Invalid boundary checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasErrors('wizard_payload.standards');

        $this->assertFalse(PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-NUMERIC-INVALID')->exists());
    }

    /** @param  array<int, array{id:int, semantic_code:?string}>  $members */
    private function contextualPayload(Machine $machine, array $members): array
    {
        return [
            'selected_machine_ids' => [$machine->id],
            'parts' => [(string) $machine->id => [['id' => 'candidate-part', 'name' => 'Candidate motor', 'description' => 'Condition part']]],
            'standards' => ['candidate-part' => [[
                'name' => 'Kondisi Pompa',
                'input_type' => 'action',
                'selection_mode' => 'contextual',
                'action_members' => $members,
                'is_required' => true,
                'is_active' => true,
            ]]],
            'schedule' => ['frequency_type' => 'daily', 'weekly_days' => [], 'monthly_day' => null, 'operational_from' => '2026-05-21'],
        ];
    }

    /**
     * Siapkan Checksheet contextual dengan tiga anggota; satu Action Condition
     * dinonaktifkan melalui service sehingga state-nya sah menurut guard lifecycle.
     *
     * @return array{0: PmChecksheet, 1: PmChecksheetStandard, 2: PmAction, 3: PmAction, 4: PmAction}
     */
    private function checksheetWithDeactivatedConditionMember(User $admin, Machine $machine): array
    {
        $stabil = PmAction::query()->create(['action_label' => 'STABIL', 'category' => PmAction::CATEGORY_CONDITION]);
        $bergetar = PmAction::query()->create(['action_label' => 'BERGETAR', 'category' => PmAction::CATEGORY_CONDITION]);
        $rusak = PmAction::query()->create(['action_label' => 'RUSAK', 'category' => PmAction::CATEGORY_CONDITION]);
        $members = [
            ['id' => $stabil->id, 'semantic_code' => 'ok'],
            ['id' => $bergetar->id, 'semantic_code' => 'ng'],
            ['id' => $rusak->id, 'semantic_code' => 'ng'],
        ];

        $this->actingAsPrime($admin)
            ->post(route('master-checksheet.vue-candidate.store'), [
                'checksheet_code' => 'CANDIDATE-INACTIVE-MEMBER',
                'checksheet_name' => 'Contextual condition checksheet',
                'is_active' => '1',
                'wizard_payload' => json_encode($this->contextualPayload($machine, $members), JSON_THROW_ON_ERROR),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $checksheet = PmChecksheet::query()->where('checksheet_code', 'CANDIDATE-INACTIVE-MEMBER')->firstOrFail();
        $standard = PmChecksheetStandard::query()->where('standard_name', 'Kondisi Pompa')->firstOrFail();

        $this->actingAsPrime($admin)
            ->patch(route('master-checksheet.actions.deactivate', $rusak->id))
            ->assertRedirect();
        $this->assertFalse($rusak->fresh()->is_active);

        return [$checksheet, $standard, $stabil, $bergetar, $rusak->fresh()];
    }

    /** @return array<int, array{0:int, 1:?string}> */
    private function membershipOf(int $standardId): array
    {
        return DB::table('pm_checksheet_standard_actions')
            ->where('pm_checksheet_standard_id', $standardId)
            ->orderBy('position')
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->position => [(int) $row->pm_action_id, $row->semantic_code]])
            ->all();
    }

    public function test_candidate_update_rejects_omitting_an_existing_machine_assignment(): void
    {
        $admin = $this->createUser('admin');
        $firstMachine = $this->createMachine('first');
        $secondMachine = $this->createMachine('second');
        [$checksheet, $firstSchedule] = $this->createChecksheetWithSchedule($firstMachine);
        $secondAssignment = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $secondMachine->id,
            'assigned_at' => now(),
        ]);
        $secondSchedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $secondAssignment->id,
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
            'start_date' => '2026-06-01',
            'generate_until' => '2026-09-01',
            'is_active' => true,
            'lifecycle_status' => 'active',
        ]);
        $scheduleDateId = DB::table('pm_schedule_dates')->insertGetId([
            'pm_schedule_id' => $secondSchedule->id,
            'machine_id' => $secondMachine->id,
            'scheduled_date' => '2026-07-01',
            'status' => 'waiting_review',
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $executionId = DB::table('pm_executions')->insertGetId([
            'pm_schedule_date_id' => $scheduleDateId,
            'machine_id' => $secondMachine->id,
            'status' => 'waiting_review',
            'started_at' => now(),
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('pm_execution_history')->insert([
            'pm_execution_id' => $executionId,
            'changed_at' => now(),
            'field_name' => 'status',
            'old_value' => 'in_progress',
            'new_value' => 'waiting_review',
            'change_note' => 'Candidate omission regression fixture',
            'created_at' => now(),
        ]);
        $payload = $this->validSchedulePayload($firstMachine, [
            'frequency_type' => $firstSchedule->frequency_type,
            'weekly_days' => $firstSchedule->weekly_days,
            'monthly_day' => $firstSchedule->monthly_day,
            'operational_from' => $firstSchedule->operational_from,
        ]);

        $response = $this->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Must remain unchanged',
                'description' => 'Rejected machine omission',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);

        $response->assertRedirect(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->assertSessionHasErrors([
                'selected_machine_ids' => 'Mesin yang sudah ditetapkan tidak dapat dihapus dari checksheet. Pilih kembali semua mesin yang ada untuk menyimpan perubahan.',
            ]);
        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame([
            $firstMachine->id,
            $secondMachine->id,
        ], $checksheet->machineAssignments()->orderBy('machine_id')->pluck('machine_id')->all());
        $this->assertSame(2, PmSchedule::query()->count());
        $this->assertDatabaseHas('pm_schedule_dates', ['id' => $scheduleDateId, 'status' => 'waiting_review']);
        $this->assertDatabaseHas('pm_executions', ['id' => $executionId, 'status' => 'waiting_review']);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $executionId,
            'field_name' => 'status',
            'new_value' => 'waiting_review',
        ]);
    }

    public function test_candidate_update_succeeds_when_all_existing_machine_assignments_are_selected(): void
    {
        $admin = $this->createUser('admin');
        $firstMachine = $this->createMachine('first');
        $secondMachine = $this->createMachine('second');
        [$checksheet, $firstSchedule] = $this->createChecksheetWithSchedule($firstMachine);
        $secondAssignment = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $secondMachine->id,
            'assigned_at' => now(),
        ]);
        PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $secondAssignment->id,
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
            'start_date' => '2026-06-01',
            'generate_until' => '2026-09-01',
            'is_active' => true,
            'lifecycle_status' => 'active',
        ]);
        $payload = $this->validSchedulePayload($firstMachine, [
            'frequency_type' => $firstSchedule->frequency_type,
            'weekly_days' => $firstSchedule->weekly_days,
            'monthly_day' => $firstSchedule->monthly_day,
            'operational_from' => $firstSchedule->operational_from,
        ]);
        $payload['selected_machine_ids'] = [(string) $firstMachine->id, (string) $secondMachine->id];
        $payload['parts'][(string) $secondMachine->id] = [
            ['id' => 'candidate-schedule-part-second', 'name' => 'Candidate schedule part second', 'description' => 'Schedule test'],
        ];
        $payload['standards']['candidate-schedule-part-second'] = $payload['standards']['candidate-schedule-part'];

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Preserved assignments update',
                'description' => 'All existing assignments retained',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id));

        $this->assertSame('Preserved assignments update', $checksheet->fresh()->checksheet_name);
        $this->assertSame(2, $checksheet->machineAssignments()->count());
    }

    public function test_candidate_put_rejects_schedule_change_until_preview_is_applied(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);

        $this->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Must not save direct schedule change',
                'description' => 'Direct update bypass attempt',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->assertSessionHasErrors('wizard_payload.schedule');

        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame('weekly', $schedule->fresh()->frequency_type);
        $this->assertSame('2026-06-01', $schedule->fresh()->operational_from->toDateString());
        $this->assertSame(0, PmScheduleDate::query()->count());
    }

    public function test_candidate_put_accepts_schedule_after_authoritative_apply(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);

        $preview = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertOk()
            ->json();

        $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.apply-schedule-update', $checksheet->id), [
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'token' => $preview['token'],
                'confirmed' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'applied');

        $this->assertSame('daily', $schedule->fresh()->frequency_type);

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Applied schedule update',
                'description' => 'Updated after apply',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id));

        $this->assertSame('Applied schedule update', $checksheet->fresh()->checksheet_name);
        $this->assertSame('daily', $schedule->fresh()->frequency_type);
        $this->assertSame('2026-07-01', $schedule->fresh()->operational_from->toDateString());
    }

    public function test_candidate_put_with_unchanged_schedule_preserves_execution_history(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-15',
            'status' => 'in_progress',
        ]);
        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $machine->id,
            'status' => 'in_progress',
        ]);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Unchanged schedule save',
                'description' => 'Preserve history',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id));

        $this->assertSame('weekly', $schedule->fresh()->frequency_type);
        $this->assertDatabaseHas('pm_schedule_dates', [
            'id' => $scheduleDate->id,
            'status' => 'in_progress',
        ]);
        $this->assertDatabaseHas('pm_executions', [
            'id' => $execution->id,
            'status' => 'in_progress',
        ]);
    }

    public function test_admin_can_edit_checksheet_with_existing_inactive_machine_and_preserve_schedule_history(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $assignment = PmChecksheetMachine::query()
            ->where('pm_checksheet_id', $checksheet->id)
            ->where('machine_id', $machine->id)
            ->firstOrFail();
        $machine->forceFill(['is_active' => false])->save();

        $scheduleDates = [
            PmScheduleDate::query()->create([
                'pm_schedule_id' => $schedule->id,
                'machine_id' => $machine->id,
                'scheduled_date' => '2026-06-15',
                'status' => 'in_progress',
            ]),
            PmScheduleDate::query()->create([
                'pm_schedule_id' => $schedule->id,
                'machine_id' => $machine->id,
                'scheduled_date' => '2026-06-18',
                'status' => 'scheduled',
            ]),
        ];
        PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDates[0]->id,
            'machine_id' => $machine->id,
            'status' => 'in_progress',
        ]);
        $scheduleConfiguration = $schedule->only([
            'pm_checksheet_machine_id',
            'frequency_type',
            'weekly_days',
            'monthly_day',
            'operational_from',
            'start_date',
            'generate_until',
            'is_active',
            'lifecycle_status',
        ]);
        $scheduleDateFields = ['operational_from', 'start_date', 'generate_until'];
        foreach ($scheduleDateFields as $field) {
            $scheduleConfiguration[$field] = $scheduleConfiguration[$field]?->toDateString();
        }
        $assignmentBefore = (array) DB::table('pm_checksheet_machines')->where('id', $assignment->id)->first();
        $scheduleDatesBefore = DB::table('pm_schedule_dates')
            ->where('pm_schedule_id', $schedule->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
        $executionsBefore = DB::table('pm_executions')
            ->whereIn('pm_schedule_date_id', array_column($scheduleDatesBefore, 'id'))
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);

        $this->actingAsPrime($admin)
            ->get(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('payload.selected_machine_ids', [$machine->id]));

        $response = $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Updated with assigned inactive machine',
                'description' => 'Ordinary master-field update',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);

        $validationErrors = app('session.store')->get('errors')?->getBag('default')->messages() ?? [];
        $this->assertSame(
            [],
            $validationErrors,
            sprintf(
                'Expected a successful Admin edit; got HTTP %d redirect to %s with validation errors %s.',
                $response->getStatusCode(),
                $response->getTargetUrl(),
                json_encode($validationErrors, JSON_THROW_ON_ERROR),
            ),
        );
        $response->assertRedirect(route('master-checksheet.show', $checksheet->id));

        $this->assertSame('Updated with assigned inactive machine', $checksheet->fresh()->checksheet_name);
        $this->assertSame($assignmentBefore, (array) DB::table('pm_checksheet_machines')->where('id', $assignment->id)->first());
        $updatedScheduleConfiguration = $schedule->fresh()->only(array_keys($scheduleConfiguration));
        foreach ($scheduleDateFields as $field) {
            $updatedScheduleConfiguration[$field] = $updatedScheduleConfiguration[$field]?->toDateString();
        }
        $this->assertSame($scheduleConfiguration, $updatedScheduleConfiguration);
        $this->assertSame($scheduleDatesBefore, DB::table('pm_schedule_dates')
            ->where('pm_schedule_id', $schedule->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all());
        $this->assertSame($executionsBefore, DB::table('pm_executions')
            ->whereIn('pm_schedule_date_id', array_column($scheduleDatesBefore, 'id'))
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all());
    }

    public function test_candidate_schedule_date_preview_uses_business_floor_and_month_end_rules(): void
    {
        $this->travelTo(Carbon::parse('2026-02-28 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');

        $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-dates'), [
                'wizard_payload' => [
                    'frequency_type' => 'monthly',
                    'operational_from' => '2026-01-31',
                    'weekly_days' => [],
                    'monthly_day' => 31,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('dates.0', '2026-02-28')
            ->assertJsonPath('dates.1', '2026-03-31')
            ->assertJsonPath('dates.2', '2026-04-30');
    }

    public function test_schedule_preview_allows_an_existing_inactive_machine_assignment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet] = $this->createChecksheetWithSchedule($machine);
        $machine->forceFill(['is_active' => false])->save();
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);

        $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertOk()
            ->assertJsonPath('status', 'normal');
    }

    public function test_candidate_update_rechecks_new_machine_activity_after_validation(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $newMachine = $this->createMachine('RACE');
        [$checksheet] = $this->createChecksheetWithSchedule($machine);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-15',
        ]);
        $payload['selected_machine_ids'][] = $newMachine->id;
        $payload['parts'][(string) $newMachine->id] = [
            ['id' => 'race-machine-part', 'name' => 'Race machine part', 'description' => 'Activity race'],
        ];
        $payload['standards']['race-machine-part'] = [[
            'name' => 'Check race machine',
            'input_type' => 'number',
            'target_value' => 10,
            'unit' => 'bar',
            'is_required' => true,
            'is_active' => true,
        ]];
        $activityChangedAtValidationIndex = null;
        $validationQueryIndex = 0;
        DB::listen(function ($query) use ($newMachine, &$activityChangedAtValidationIndex, &$validationQueryIndex): void {
            // Simulasi race: mesin baru dinonaktifkan sesudah query exists untuk
            // mesin tersebut lulus, sehingga validasi awal tetap sukses.
            // Laravel 13.46 merepresentasikan ID binding sebagai numeric string,
            // sedangkan versi sebelumnya integer; normalisasi dibatasi pada
            // binding posisi pertama (kolom id) dan hanya menerima int/string.
            if (! str_contains(strtolower($query->sql), 'from "machines"')
                || ! str_contains(strtolower($query->sql), 'count(*)')) {
                return;
            }
            $validationQueryIndex++;
            if ($activityChangedAtValidationIndex !== null) {
                return;
            }
            $machineIdBinding = $query->bindings[0] ?? null;
            if ((is_int($machineIdBinding) || is_string($machineIdBinding))
                && (string) $machineIdBinding === (string) $newMachine->id) {
                $activityChangedAtValidationIndex = $validationQueryIndex;
                DB::table('machines')->where('id', $newMachine->id)->update(['is_active' => false]);
            }
        });

        $response = $this->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Reject machine deactivated during validation',
                'description' => 'Activity changed after validation',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);
        $errors = app('session.store')->get('errors')?->getBag('default')->messages() ?? [];
        // Deaktivasi wajib terjadi tepat sesudah query exists mesin baru (indeks
        // ke-2); bila lebih awal, penolakan berasal dari validasi awal.
        $this->assertSame(2, $activityChangedAtValidationIndex, 'The race listener must deactivate the newly selected machine after its existence query passes.');
        $this->assertFalse((bool) $newMachine->fresh()->is_active, 'The newly selected machine must be inactive after the simulated race.');
        // Penolakan berasal dari recheck lockCandidateScheduleRows() yang
        // memakai key selected_machine_ids, bukan dari validasi awal (key *.1).
        $this->assertSame(
            ['selected_machine_ids' => ['Mesin tidak valid atau sudah nonaktif.']],
            $errors,
            sprintf('Expected the post-validation machine lock to reject this selection; got %s.', json_encode($errors, JSON_THROW_ON_ERROR)),
        );
        $response->assertRedirect(route('master-checksheet.vue-candidate.edit', $checksheet->id));
        $this->assertSame(1, PmChecksheetMachine::query()->count());
        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
    }

    public function test_candidate_put_rejects_new_machine_without_persisted_schedule_assignment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $newMachine = $this->createMachine('NEW');
        [$checksheet] = $this->createChecksheetWithSchedule($machine);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);
        $payload['selected_machine_ids'][] = $newMachine->id;
        $payload['parts'][(string) $newMachine->id] = [
            ['id' => 'candidate-new-machine-part', 'name' => 'New machine part', 'description' => 'Schedule test'],
        ];
        $payload['standards']['candidate-new-machine-part'] = [
            [
                'name' => 'Check new machine pressure',
                'input_type' => 'number',
                'target_value' => 10,
                'unit' => 'bar',
                'is_required' => true,
                'is_active' => true,
            ],
        ];

        $this->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Must reject unpreviewed machine schedule',
                'description' => 'New machine bypass attempt',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->assertSessionHasErrors('wizard_payload.schedule');

        $this->assertSame(1, PmChecksheetMachine::query()->count());
        $this->assertSame(1, PmSchedule::query()->count());
        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
    }

    public function test_admin_cannot_add_new_inactive_machine_to_candidate_checksheet(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $inactiveMachine = $this->createMachine('INACTIVE');
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $inactiveMachine->forceFill(['is_active' => false])->save();
        $scheduleDates = [
            PmScheduleDate::query()->create([
                'pm_schedule_id' => $schedule->id,
                'machine_id' => $machine->id,
                'scheduled_date' => '2026-06-15',
                'status' => 'in_progress',
            ]),
            PmScheduleDate::query()->create([
                'pm_schedule_id' => $schedule->id,
                'machine_id' => $machine->id,
                'scheduled_date' => '2026-06-18',
                'status' => 'scheduled',
            ]),
        ];
        PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDates[0]->id,
            'machine_id' => $machine->id,
            'status' => 'in_progress',
        ]);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);
        $payload['selected_machine_ids'][] = $inactiveMachine->id;
        $payload['parts'][(string) $inactiveMachine->id] = [
            ['id' => 'candidate-inactive-part', 'name' => 'Inactive machine part', 'description' => 'Valid candidate part'],
        ];
        $payload['standards']['candidate-inactive-part'] = [
            [
                'name' => 'Check inactive machine pressure',
                'input_type' => 'number',
                'target_value' => 10,
                'unit' => 'bar',
                'is_required' => true,
                'is_active' => true,
            ],
        ];
        $assignmentRowsBefore = DB::table('pm_checksheet_machines')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
        $scheduleRowsBefore = DB::table('pm_schedules')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
        $scheduleDateRowsBefore = DB::table('pm_schedule_dates')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
        $executionRowsBefore = DB::table('pm_executions')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        $response = $this->actingAsPrime($admin)
            ->from(route('master-checksheet.vue-candidate.edit', $checksheet->id))
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Must reject new inactive machine',
                'description' => 'New inactive machine must not be assigned',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);

        $response->assertRedirect(route('master-checksheet.edit', $checksheet->id))
            ->assertSessionHasErrors([
                'selected_machine_ids.1' => 'Mesin tidak valid atau sudah nonaktif.',
            ]);
        $errors = app('session.store')->get('errors')->getBag('default')->messages();
        $this->assertSame(['selected_machine_ids.1'], array_keys($errors));
        $this->assertDatabaseMissing('pm_checksheet_machines', [
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $inactiveMachine->id,
        ]);
        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame($assignmentRowsBefore, DB::table('pm_checksheet_machines')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all());
        $this->assertSame($scheduleRowsBefore, DB::table('pm_schedules')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all());
        $this->assertSame($scheduleDateRowsBefore, DB::table('pm_schedule_dates')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all());
        $this->assertSame($executionRowsBefore, DB::table('pm_executions')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all());
    }

    public function test_candidate_guard_and_update_share_the_existing_lock_order_in_one_transaction(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet] = $this->createChecksheetWithSchedule($machine);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);
        $baselineTransactionLevel = DB::connection()->transactionLevel();
        $queries = [];
        DB::connection()->beforeExecuting(function (string $query) use (&$queries): void {
            $queries[] = [
                'sql' => strtolower($query),
                'transaction_level' => DB::connection()->transactionLevel(),
            ];
        });

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Atomic candidate update',
                'description' => 'Guard under existing lock order',
                'is_active' => '1',
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id));

        $checksheetLock = array_key_first(array_filter(
            $queries,
            fn (array $query): bool => $query['transaction_level'] > $baselineTransactionLevel
                && str_starts_with($query['sql'], 'select * from "pm_checksheets"')
                && (str_contains($query['sql'], 'where "id" = ?')
                    || str_contains($query['sql'], '"pm_checksheets"."id" = ?')),
        ));
        $machineLock = array_key_first(array_filter(
            $queries,
            fn (array $query): bool => $query['transaction_level'] > $baselineTransactionLevel
                && str_contains($query['sql'], 'from "machines"')
                && str_contains($query['sql'], 'where "id" in')
                && str_contains($query['sql'], 'order by "id" asc'),
        ));
        $scheduleGuard = array_key_first(array_filter(
            $queries,
            fn (array $query): bool => $query['transaction_level'] > $baselineTransactionLevel
                && str_starts_with($query['sql'], 'select * from "pm_schedules"')
                && str_contains($query['sql'], 'where "lifecycle_status" in')
                && str_contains($query['sql'], 'exists (select * from "pm_checksheet_machines"'),
        ));
        $childMutation = array_key_first(array_filter(
            $queries,
            fn (array $query): bool => $query['transaction_level'] > $baselineTransactionLevel
                && preg_match(
                    '/\b(update|insert into)\s+"?(pm_checksheets|pm_checksheet_machines|pm_checksheet_parts|pm_checksheet_standards|pm_schedules)/i',
                    $query['sql'],
                ) === 1,
        ));

        $this->assertNotNull($checksheetLock, 'The candidate update must lock its checksheet in a transaction.');
        $this->assertNotNull($machineLock, 'The candidate update must lock selected machines in ascending order.');
        $this->assertNotNull($scheduleGuard, 'The schedule guard query must run in that transaction.');
        $this->assertNotNull($childMutation, 'The candidate update must persist child or checksheet changes.');
        $this->assertSame($baselineTransactionLevel + 1, $queries[$checksheetLock]['transaction_level']);
        $this->assertSame($baselineTransactionLevel + 1, $queries[$machineLock]['transaction_level']);
        $this->assertSame($baselineTransactionLevel + 1, $queries[$scheduleGuard]['transaction_level']);
        $this->assertLessThan($machineLock, $checksheetLock);
        $this->assertLessThan($scheduleGuard, $machineLock);
        $this->assertLessThan($childMutation, $scheduleGuard);
    }

    public function test_candidate_preview_apply_creates_new_machine_assignment_and_preserves_history(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $newMachine = $this->createMachine('NEW');
        $otherMachine = $this->createMachine('OTHER');
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $existingAssignment = PmChecksheetMachine::query()
            ->where('pm_checksheet_id', $checksheet->id)
            ->where('machine_id', $machine->id)
            ->firstOrFail();
        $existingAssignment->forceFill([
            'assigned_at' => Carbon::parse('2026-01-15 09:30:00', 'Asia/Jakarta'),
            'created_by' => $admin->id,
        ])->save();
        $existingAssignmentId = $existingAssignment->id;
        $protectedDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-15',
            'status' => 'in_progress',
        ]);
        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $protectedDate->id,
            'machine_id' => $machine->id,
            'status' => 'in_progress',
        ]);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);
        $payload['selected_machine_ids'][] = $newMachine->id;
        $payload['parts'][(string) $newMachine->id] = [
            ['id' => 'candidate-new-machine-part', 'name' => 'New machine part', 'description' => 'Schedule test'],
        ];
        $payload['standards']['candidate-new-machine-part'] = [[
            'name' => 'Check new machine pressure',
            'input_type' => 'number',
            'target_value' => 10,
            'unit' => 'bar',
            'is_required' => true,
            'is_active' => true,
        ]];

        $preview = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertOk()
            ->assertJsonPath('candidate_assignments.0.machine_id', $newMachine->id)
            ->json();

        $this->assertDatabaseMissing('pm_checksheet_machines', [
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $newMachine->id,
        ]);

        $stalePayload = $payload;
        $stalePayload['selected_machine_ids'][] = $otherMachine->id;
        $stalePayload['parts'][(string) $otherMachine->id] = [
            ['id' => 'candidate-stale-machine-part', 'name' => 'Stale machine part', 'description' => 'Token binding test'],
        ];
        $stalePayload['standards']['candidate-stale-machine-part'] = [[
            'name' => 'Check stale machine',
            'input_type' => 'number',
            'target_value' => 1,
            'unit' => 'bar',
            'is_required' => true,
            'is_active' => true,
        ]];
        $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id), $this->candidateApplyRequestBody(
                $checksheet,
                $stalePayload,
                $preview['token'],
                'Must reject stale machine selection',
                'Changed selection after preview',
            ))
            ->assertStatus(409)
            ->assertJsonPath('status', 'stale');

        $this->assertDatabaseMissing('pm_checksheet_machines', [
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $newMachine->id,
        ]);
        $this->assertDatabaseMissing('pm_checksheet_machines', [
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $otherMachine->id,
        ]);

        $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id), $this->candidateApplyRequestBody(
                $checksheet,
                $payload,
                $preview['token'],
                'Applied candidate schedule and assignment',
                'New machine through preview and apply',
            ))
            ->assertOk()
            ->assertJsonPath('status', 'applied')
            ->assertJsonPath('counts.created', $preview['counts']['created']);
        $this->assertSame(1, PmChecksheetMachine::query()
            ->where('pm_checksheet_id', $checksheet->id)
            ->where('machine_id', $newMachine->id)
            ->count());

        $assignment = PmChecksheetMachine::query()
            ->where('pm_checksheet_id', $checksheet->id)
            ->where('machine_id', $newMachine->id)
            ->firstOrFail();
        $newSchedule = PmSchedule::query()
            ->where('pm_checksheet_machine_id', $assignment->id)
            ->currentEra()
            ->firstOrFail();

        $this->assertSame('Applied candidate schedule and assignment', $checksheet->fresh()->checksheet_name);
        $this->assertSame('daily', $newSchedule->frequency_type);
        $persistedExistingAssignment = $existingAssignment->fresh();
        $this->assertSame($existingAssignmentId, $persistedExistingAssignment->id);
        $this->assertSame('2026-01-15 09:30:00', $persistedExistingAssignment->assigned_at->toDateTimeString());
        $this->assertSame($admin->id, $persistedExistingAssignment->created_by);
        $this->assertDatabaseHas('pm_schedule_dates', [
            'pm_schedule_id' => $newSchedule->id,
            'machine_id' => $newMachine->id,
            'scheduled_date' => '2026-07-01 00:00:00',
            'status' => 'scheduled',
        ]);
        $this->assertDatabaseHas('pm_checksheet_parts', [
            'pm_checksheet_machine_id' => $assignment->id,
            'part_name' => 'New machine part',
        ]);
        $this->assertNotNull(PmChecksheetStandard::query()
            ->where('standard_name', 'Check new machine pressure')
            ->first());
        $this->assertDatabaseHas('pm_schedule_dates', [
            'id' => $protectedDate->id,
            'status' => 'in_progress',
        ]);
        $this->assertDatabaseHas('pm_executions', [
            'id' => $execution->id,
            'status' => 'in_progress',
        ]);
    }

    public function test_candidate_apply_persists_request_from_node_builder_with_valid_preview_token(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $initialSchedule] = $this->createChecksheetWithSchedule($machine);
        $wizardPayload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);
        $wizardPayloadJson = json_encode($wizardPayload, JSON_THROW_ON_ERROR);

        $preview = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => $wizardPayloadJson,
            ])
            ->assertOk()
            ->json();
        $this->assertIsString($preview['token'] ?? null);
        $this->assertSame(64, strlen($preview['token']));

        $requestBody = $this->buildCandidateApplyRequestJsonWithNode([
            'form' => [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Persisted from Node Apply builder',
                'description' => 'Cross-runtime request regression',
                'is_active' => '1',
            ],
            'wizardPayload' => $wizardPayloadJson,
            'token' => $preview['token'],
        ]);
        $response = $this->actingAsPrime($admin)->call(
            'POST',
            route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $requestBody,
        );

        $response->assertOk()->assertJsonPath('status', 'applied');
        $currentSchedule = PmSchedule::query()
            ->where('pm_checksheet_machine_id', $initialSchedule->pm_checksheet_machine_id)
            ->currentEra()
            ->firstOrFail();
        $persistedChecksheet = $checksheet->fresh();
        $this->assertSame('Persisted from Node Apply builder', $persistedChecksheet->checksheet_name);
        $this->assertSame('Cross-runtime request regression', $persistedChecksheet->description);
        $this->assertTrue($persistedChecksheet->is_active);
        $this->assertSame('daily', $currentSchedule->frequency_type);
        $this->assertSame('2026-07-01', Carbon::parse($currentSchedule->operational_from)->toDateString());
        $this->assertDatabaseHas('pm_checksheet_parts', [
            'pm_checksheet_machine_id' => $initialSchedule->pm_checksheet_machine_id,
            'part_name' => 'Candidate schedule part',
        ]);
    }

    public function test_candidate_apply_rejects_stale_request_from_node_builder_without_changes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $existingDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-20',
            'status' => 'scheduled',
        ]);
        $wizardPayload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);
        $wizardPayloadJson = json_encode($wizardPayload, JSON_THROW_ON_ERROR);

        $preview = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => $wizardPayloadJson,
            ])
            ->assertOk()
            ->json();
        $this->assertIsString($preview['token'] ?? null);
        $this->assertSame(64, strlen($preview['token']));

        $stalePayload = $wizardPayload;
        $stalePayload['schedule']['operational_from'] = '2026-07-02';
        $stalePayloadJson = json_encode($stalePayload, JSON_THROW_ON_ERROR);
        $dateCountBeforeApply = PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->count();
        $requestBody = $this->buildCandidateApplyRequestJsonWithNode([
            'form' => [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Stale request must not persist',
                'description' => 'Stale request must not persist',
                'is_active' => '0',
            ],
            'wizardPayload' => $stalePayloadJson,
            'token' => $preview['token'],
        ]);
        $response = $this->actingAsPrime($admin)->call(
            'POST',
            route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $requestBody,
        );

        $response->assertStatus(409)->assertJsonPath('status', 'stale');
        $persistedChecksheet = $checksheet->fresh();
        $this->assertSame('Preview Checksheet', $persistedChecksheet->checksheet_name);
        $this->assertNull($persistedChecksheet->description);
        $this->assertTrue($persistedChecksheet->is_active);
        $this->assertSame('weekly', $schedule->fresh()->frequency_type);
        $this->assertSame('2026-06-01', Carbon::parse($schedule->fresh()->operational_from)->toDateString());
        $this->assertSame($dateCountBeforeApply, PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->count());
        $this->assertDatabaseHas('pm_schedule_dates', [
            'id' => $existingDate->id,
            'pm_schedule_id' => $schedule->id,
            'status' => 'scheduled',
        ]);
    }

    /**
     * @param  array{form: array<string, string>, wizardPayload: string, token: string}  $fixture
     */
    private function buildCandidateApplyRequestJsonWithNode(array $fixture): string
    {
        $process = new Process(
            ['node', base_path('tests/JavaScript/candidate-apply-request-runner.js')],
            base_path(),
        );
        $process->setInput(json_encode($fixture, JSON_THROW_ON_ERROR));
        $process->setTimeout(5);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertNotSame('', $process->getOutput());

        return $process->getOutput();
    }

    public function test_candidate_apply_rolls_back_schedule_when_master_update_fails_after_apply(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $existingDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-20',
            'status' => 'scheduled',
        ]);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);

        $preview = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])
            ->assertOk()
            ->json();
        $dateCountBeforeApply = PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->count();
        $checksheetService = \Mockery::mock(PmChecksheetService::class);
        $checksheetService->shouldReceive('update')
            ->once()
            ->andThrow(ValidationException::withMessages([
                'wizard_payload' => 'Simulated candidate master update failure.',
            ]));
        $this->app->instance(PmChecksheetService::class, $checksheetService);

        $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id), $this->candidateApplyRequestBody(
                $checksheet,
                $payload,
                $preview['token'],
                'Should roll back after failed update',
                'Failure after schedule apply',
            ))
            ->assertUnprocessable()
            ->assertJsonPath('errors.wizard_payload.0', 'Simulated candidate master update failure.');

        $this->assertSame('weekly', $schedule->fresh()->frequency_type);
        $this->assertSame('2026-06-01', Carbon::parse($schedule->fresh()->operational_from)->toDateString());
        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame($dateCountBeforeApply, PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->count());
        $this->assertDatabaseHas('pm_schedule_dates', [
            'id' => $existingDate->id,
            'pm_schedule_id' => $schedule->id,
            'status' => 'scheduled',
        ]);
        $this->assertDatabaseMissing('pm_schedule_dates', [
            'pm_schedule_id' => $schedule->id,
            'scheduled_date' => '2026-07-01 00:00:00',
        ]);
    }

    public function test_candidate_apply_rolls_back_all_assignments_if_the_last_machine_cannot_materialize(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $first = $this->createMachine('FIRST');
        $last = $this->createMachine('LAST');
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $stale = $schedule->scheduleDates()->create([
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-20',
            'status' => 'scheduled',
        ])->fresh();
        $before = $stale->getAttributes();
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);
        foreach ([$first, $last] as $additional) {
            $partKey = 'addition-'.$additional->id;
            $payload['selected_machine_ids'][] = $additional->id;
            $payload['parts'][$additional->id] = [['id' => $partKey, 'name' => 'Additional pump']];
            $payload['standards'][$partKey] = $payload['standards']['candidate-schedule-part'];
        }

        $preview = $this->actingAsPrime($admin)->postJson(
            route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id),
            ['wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR)],
        )->assertOk()->json();
        $this->assertSame(['2026-06-20'], $preview['impact']['removed']);
        $this->assertSame(3, array_count_values($preview['impact']['created'])['2026-07-01']);
        $requestBody = $this->candidateApplyRequestBody($checksheet, $payload, $preview['token'], 'Applied across machines', 'Atomic schedule apply');
        $route = route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id);

        $event = 'eloquent.creating: '.PmScheduleDate::class;
        Event::listen($event, function (PmScheduleDate $date) use ($first, $last, $stale): void {
            if ((int) $date->machine_id === $last->id) {
                $this->assertTrue(PmScheduleDate::withTrashed()->findOrFail($stale->id)->trashed());
                $this->assertTrue(PmScheduleDate::query()->where('machine_id', $first->id)->exists());
                throw ValidationException::withMessages(['schedule' => 'Simulasi materialisasi mesin terakhir gagal.']);
            }
        });
        try {
            $this->postJson($route, $requestBody)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('schedule');
        } finally {
            Event::forget($event);
        }

        $this->assertSame($before, $stale->fresh()->getAttributes());
        $this->assertSame('weekly', $schedule->fresh()->frequency_type);
        $this->assertSame('Preview Checksheet', $checksheet->fresh()->checksheet_name);
        $this->assertSame([$machine->id], $checksheet->machineAssignments()->pluck('machine_id')->all());
        $this->assertSame(1, PmSchedule::query()->count());
        $this->assertSame(1, PmScheduleDate::withTrashed()->count());

        $this->postJson($route, $requestBody)
            ->assertOk()
            ->assertJsonPath('counts.created', $preview['counts']['created']);
        foreach ([$machine, $first, $last] as $expected) {
            $this->assertSame(1, PmScheduleDate::withTrashed()
                ->where('machine_id', $expected->id)
                ->whereDate('scheduled_date', '2026-07-01')
                ->count());
        }
    }

    public function test_candidate_inactive_target_is_bound_to_preview_and_does_not_materialize_new_machine(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        $additional = $this->createMachine('INACTIVE-TARGET');
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $schedule->update(['frequency_type' => 'daily', 'weekly_days' => null]);
        $history = $schedule->scheduleDates()->create([
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-13',
            'status' => 'in_progress',
        ]);
        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $history->id,
            'machine_id' => $machine->id,
            'status' => 'in_progress',
        ]);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-07-01',
        ]);
        $payload['selected_machine_ids'][] = $additional->id;
        $payload['parts'][(string) $additional->id] = [['id' => 'inactive-target-part', 'name' => 'Additional pump']];
        $payload['standards']['inactive-target-part'] = $payload['standards']['candidate-schedule-part'];
        $wizardPayload = json_encode($payload, JSON_THROW_ON_ERROR);
        $previewRoute = route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id);
        $applyRoute = route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id);
        $this->actingAsPrime($admin);
        $activePreview = $this->postJson($previewRoute, [
            'wizard_payload' => $wizardPayload,
            'is_active' => true,
        ])->assertOk()->json();
        $this->assertGreaterThan(0, $activePreview['counts']['created']);
        $inactiveRequest = $this->candidateApplyRequestBody($checksheet, $payload, $activePreview['token'], 'Inactive target', 'No new occurrences');
        $inactiveRequest['is_active'] = false;

        $this->postJson($applyRoute, $inactiveRequest)
            ->assertConflict()
            ->assertJsonPath('status', 'stale')
            ->assertJsonPath('preview.counts.created', 0);
        $this->assertTrue($checksheet->fresh()->is_active);
        $this->assertSame('daily', $schedule->fresh()->frequency_type);
        $this->assertSame([$machine->id], $checksheet->machineAssignments()->pluck('machine_id')->all());
        $this->assertSame([$history->id], PmScheduleDate::withTrashed()->pluck('id')->all());

        $inactivePreview = $this->postJson($previewRoute, [
            'wizard_payload' => $wizardPayload,
            'is_active' => false,
        ])->assertOk()->assertJsonPath('counts.created', 0)->json();
        $inactiveRequest['token'] = $inactivePreview['token'];
        $this->postJson($applyRoute, $inactiveRequest)
            ->assertOk()
            ->assertJsonPath('status', 'applied')
            ->assertJsonPath('counts.created', 0);
        $this->assertFalse($checksheet->fresh()->is_active);
        $this->assertSame(2, PmSchedule::query()->count());
        $updatedSchedule = $schedule->fresh();
        $this->assertSame('weekly', $updatedSchedule->frequency_type);
        $this->assertSame([1, 4], $updatedSchedule->weekly_days);
        $this->assertSame('2026-07-01', $updatedSchedule->operational_from->toDateString());
        $this->assertSame([$history->id], PmScheduleDate::withTrashed()->pluck('id')->all());
        $this->assertSame('in_progress', $history->fresh()->status);
        $this->assertNull($history->fresh()->deleted_at);
        $this->assertSame('in_progress', $execution->fresh()->status);
        $this->assertSame($history->id, $execution->fresh()->pm_schedule_date_id);
    }

    public function test_candidate_preview_apply_daily_to_weekly_preserves_protected_history_and_execution(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $schedule->forceFill([
            'frequency_type' => 'daily',
            'weekly_days' => null,
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
            'start_date' => '2026-06-01',
            'generate_until' => '2026-09-01',
        ])->save();
        $approvedDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-10',
            'status' => 'approved',
        ]);
        $approvedExecution = PmExecution::query()->create([
            'pm_schedule_date_id' => $approvedDate->id,
            'machine_id' => $machine->id,
            'status' => 'approved',
        ]);
        $inProgressDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-17',
            'status' => 'in_progress',
        ]);
        $inProgressExecution = PmExecution::query()->create([
            'pm_schedule_date_id' => $inProgressDate->id,
            'machine_id' => $machine->id,
            'status' => 'in_progress',
        ]);
        $cancellableDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-16',
            'status' => 'scheduled',
        ]);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);

        $preview = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'normal')
            ->json();
        $this->assertContains('2026-06-16', $preview['impact']['removed']);
        $this->assertContains('2026-06-17', $preview['impact']['protected']);
        $this->assertNotContains('2026-06-10', $preview['impact']['removed']);
        $this->assertSame(1, $preview['counts']['removed']);
        $this->assertSame(1, $preview['counts']['protected']);
        $this->assertGreaterThan(0, $preview['counts']['created']);

        $apply = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id), $this->candidateApplyRequestBody(
                $checksheet,
                $payload,
                $preview['token'],
                'Applied daily to weekly',
                'Protected history and execution',
            ))
            ->assertOk()
            ->assertJsonPath('status', 'applied')
            ->json();
        $this->assertSame(1, $apply['counts']['removed']);
        $this->assertSame(1, $apply['counts']['protected']);
        $this->assertSame($preview['counts']['created'], $apply['counts']['created']);

        $freshSchedule = $schedule->fresh();
        $this->assertSame('weekly', $freshSchedule->frequency_type);
        $this->assertSame([1, 4], array_map('intval', $freshSchedule->weekly_days));
        $this->assertSame('approved', $approvedDate->fresh()->status);
        $this->assertNull($approvedDate->fresh()->deleted_at);
        $this->assertSame('approved', $approvedExecution->fresh()->status);
        $this->assertNull($approvedExecution->fresh()->deleted_at);
        $this->assertSame('in_progress', $inProgressDate->fresh()->status);
        $this->assertNull($inProgressDate->fresh()->deleted_at);
        $this->assertSame('in_progress', $inProgressExecution->fresh()->status);
        $this->assertNull($inProgressExecution->fresh()->deleted_at);
        $this->assertSoftDeleted('pm_schedule_dates', ['id' => $cancellableDate->id]);
        $this->assertSame(
            0,
            DB::table('pm_schedule_dates')
                ->where('pm_schedule_id', $schedule->id)
                ->whereNull('deleted_at')
                ->selectRaw('scheduled_date, COUNT(*) AS aggregate')
                ->groupBy('scheduled_date')
                ->havingRaw('COUNT(*) > 1')
                ->get()
                ->count(),
        );
    }

    public function test_candidate_weekly_to_daily_reactivation_uses_lifecycle_floor_without_inactive_gap_or_duplicates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $admin = $this->createUser('admin');
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $approvedDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-08',
            'status' => 'approved',
        ]);
        $approvedExecution = PmExecution::query()->create([
            'pm_schedule_date_id' => $approvedDate->id,
            'machine_id' => $machine->id,
            'status' => 'approved',
        ]);
        $retainedDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-18',
            'status' => 'scheduled',
        ]);
        $weeklyPayload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);

        $this->actingAsPrime($admin)
            ->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => 'Deactivated before reactivation',
                'description' => 'Status-only deactivation through ordinary update',
                'is_active' => false,
                'wizard_payload' => json_encode($weeklyPayload, JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect(route('master-checksheet.show', $checksheet->id));
        $this->assertFalse($checksheet->fresh()->is_active);
        $this->assertSame('weekly', $schedule->fresh()->frequency_type);
        $this->assertSame(1, PmSchedule::query()->count());
        $this->assertSame(2, PmScheduleDate::query()->where('pm_schedule_id', $schedule->id)->count());

        Carbon::setTestNow(Carbon::parse('2026-06-18 00:00:00', 'Asia/Jakarta'));
        $dailyPayload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'daily',
            'weekly_days' => [],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);
        $preview = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.preview-schedule-update', $checksheet->id), [
                'wizard_payload' => json_encode($dailyPayload, JSON_THROW_ON_ERROR),
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'normal')
            ->json();
        $this->assertGreaterThan(0, $preview['counts']['created']);
        $this->assertSame([], $preview['impact']['removed']);
        $this->assertContains('2026-06-18', $preview['impact']['retained']);
        $this->assertNotContains('2026-06-16', $preview['impact']['created']);
        $this->assertNotContains('2026-06-17', $preview['impact']['created']);

        $apply = $this->actingAsPrime($admin)
            ->postJson(route('master-checksheet.vue-candidate.apply-schedule-update', $checksheet->id), $this->candidateApplyRequestBody(
                $checksheet,
                $dailyPayload,
                $preview['token'],
                'Reactivated weekly to daily',
                'Reactivation respects the lifecycle floor',
            ))
            ->assertOk()
            ->json();
        $this->assertSame('applied', $apply['status']);
        $this->assertSame($preview['counts']['created'], $apply['counts']['created']);
        $this->assertTrue($checksheet->fresh()->is_active);
        $freshSchedule = $schedule->fresh();
        $this->assertSame('daily', $freshSchedule->frequency_type);
        $this->assertNull($freshSchedule->weekly_days);
        $this->assertSame(1, PmSchedule::query()->count());
        $this->assertFalse(PmScheduleDate::withTrashed()
            ->where('pm_schedule_id', $schedule->id)
            ->whereDate('scheduled_date', '2026-06-16')
            ->exists());
        $this->assertFalse(PmScheduleDate::withTrashed()
            ->where('pm_schedule_id', $schedule->id)
            ->whereDate('scheduled_date', '2026-06-17')
            ->exists());
        $this->assertSame(1, PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->whereDate('scheduled_date', '2026-06-18')
            ->count());
        $this->assertSame($retainedDate->id, PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->whereDate('scheduled_date', '2026-06-18')
            ->value('id'));
        $this->assertTrue(PmScheduleDate::query()
            ->where('pm_schedule_id', $schedule->id)
            ->whereDate('scheduled_date', '2026-06-19')
            ->exists());
        $this->assertSame('approved', $approvedDate->fresh()->status);
        $this->assertNull($approvedDate->fresh()->deleted_at);
        $this->assertSame('approved', $approvedExecution->fresh()->status);
        $this->assertNull($approvedExecution->fresh()->deleted_at);
        $this->assertSame(
            0,
            DB::table('pm_schedule_dates')
                ->where('pm_schedule_id', $schedule->id)
                ->whereNull('deleted_at')
                ->selectRaw('scheduled_date, COUNT(*) AS aggregate')
                ->groupBy('scheduled_date')
                ->havingRaw('COUNT(*) > 1')
                ->get()
                ->count(),
        );
    }

    public function test_candidate_status_only_roundtrip_does_not_reopen_an_ended_schedule(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 00:00:00', 'Asia/Jakarta'));
        $machine = $this->createMachine();
        [$checksheet, $schedule] = $this->createChecksheetWithSchedule($machine);
        $schedule->update(['lifecycle_status' => 'ended', 'is_active' => false]);
        $historicalDate = $schedule->scheduleDates()->create([
            'machine_id' => $machine->id,
            'scheduled_date' => '2026-06-11',
            'status' => 'missed',
        ]);
        $payload = $this->validSchedulePayload($machine, [
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
        ]);
        $this->actingAsPrime($this->createUser('admin'));

        foreach ([false, true] as $status) {
            $this->put(route('master-checksheet.vue-candidate.update', $checksheet->id), [
                'checksheet_code' => $checksheet->checksheet_code,
                'checksheet_name' => $checksheet->checksheet_name,
                'is_active' => $status,
                'wizard_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ])->assertSessionHasNoErrors()->assertRedirect(route('master-checksheet.show', $checksheet->id));

            $this->assertSame($status, $checksheet->fresh()->is_active);
            $this->assertSame('ended', $schedule->fresh()->lifecycle_status);
            $this->assertSame([$schedule->id], PmSchedule::withTrashed()->pluck('id')->all());
            $this->assertSame([$historicalDate->id], PmScheduleDate::withTrashed()->pluck('id')->all());
            $this->assertSame('missed', $historicalDate->fresh()->status);
            $this->assertNull($historicalDate->fresh()->deleted_at);
        }
    }

    /**
     * @param  array<string, mixed>  $wizardPayload
     * @return array<string, mixed>
     */
    private function candidateApplyRequestBody(
        PmChecksheet $checksheet,
        array $wizardPayload,
        string $token,
        string $checksheetName,
        string $description,
    ): array {
        return [
            'checksheet_code' => $checksheet->checksheet_code,
            'checksheet_name' => $checksheetName,
            'description' => $description,
            'is_active' => true,
            'wizard_payload' => json_encode($wizardPayload, JSON_THROW_ON_ERROR),
            'token' => $token,
            'confirmed' => 1,
        ];
    }

    /**
     * @return array{0: PmChecksheet, 1: PmSchedule}
     */
    private function createChecksheetWithSchedule(Machine $machine): array
    {
        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'CANDIDATE-SCHEDULE',
            'checksheet_name' => 'Preview Checksheet',
            'is_active' => true,
            'assignment_history_known' => true,
        ]);
        $assignment = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $machine->id,
            'assigned_at' => now(),
        ]);
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $assignment->id,
            'frequency_type' => 'weekly',
            'weekly_days' => [1, 4],
            'monthly_day' => null,
            'operational_from' => '2026-06-01',
            'start_date' => '2026-06-01',
            'generate_until' => '2026-09-01',
            'is_active' => true,
            'lifecycle_status' => 'active',
        ]);

        return [$checksheet, $schedule];
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return array<string, mixed>
     */
    private function validSchedulePayload(Machine $machine, array $schedule): array
    {
        return [
            'selected_machine_ids' => [$machine->id],
            'parts' => [
                (string) $machine->id => [
                    ['id' => 'candidate-schedule-part', 'name' => 'Candidate schedule part', 'description' => 'Schedule test'],
                ],
            ],
            'standards' => [
                'candidate-schedule-part' => [
                    [
                        'name' => 'Check candidate pressure',
                        'input_type' => 'number',
                        'target_value' => 10,
                        'unit' => 'bar',
                        'is_required' => true,
                        'is_active' => true,
                    ],
                ],
            ],
            'schedule' => $schedule,
        ];
    }

    private function createMachine(string $suffix = ''): Machine
    {
        $suffix = $suffix === '' ? '' : '-'.$suffix;
        $location = Location::query()->create([
            'location_code' => 'CANDIDATE-LOC'.$suffix,
            'location_name' => 'Candidate line'.$suffix,
            'is_active' => true,
        ]);

        return Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'CANDIDATE-MACHINE'.$suffix,
            'machine_name' => 'Candidate machine'.$suffix,
            'qr_token' => 'candidate-machine-qr'.$suffix,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<int, int|string>  $actionIds
     * @return array<string, mixed>
     */
    private function validPayload(Machine $machine, array $actionIds): array
    {
        return [
            'selected_machine_ids' => [$machine->id],
            'parts' => [
                (string) $machine->id => [
                    ['id' => 'candidate-part', 'name' => 'Candidate motor', 'description' => 'Nested part'],
                ],
            ],
            'standards' => [
                'candidate-part' => [
                    [
                        'name' => 'Check candidate state',
                        'input_type' => 'action',
                        'selection_mode' => 'multiple',
                        'action_options' => [],
                        'action_ids' => array_map('strval', $actionIds),
                        'is_required' => true,
                        'is_active' => true,
                    ],
                ],
            ],
            'schedule' => [
                'frequency_type' => 'daily',
                'weekly_days' => [],
                'monthly_day' => null,
                'operational_from' => '2026-05-21',
            ],
        ];
    }

    private function createUser(string $role): User
    {
        return User::query()->create([
            'name' => ucfirst($role).' candidate',
            'username' => $role.'.checksheet.candidate',
            'password' => Hash::make('password'),
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
