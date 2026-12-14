<?php

namespace Tests\Feature\Feature\PM;

use App\Models\Breakdown;
use App\Models\Location;
use App\Models\Machine;
use App\Models\PmAction;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmChecksheetPart;
use App\Models\PmChecksheetStandard;
use App\Models\PmExecution;
use App\Models\PmExecutionMedia;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Regression untuk keputusan frontend PM Executor V2.
 *
 * `pm.executor_v2_enabled` adalah satu-satunya pemilih frontend; ketika aktif,
 * seluruh kontrak execution yang didukung (preview contextual V2, preview numeric
 * non-contextual, Draft legacy, dan Draft contextual V2) dirender melalui Inertia
 * `PM/Executor/Show`. Pemilihan kontrak data tetap milik `hasV2Definition()`.
 */
class PmExecutorV2VueCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected User $operator;

    protected User $admin;

    protected Machine $machine;

    protected PmScheduleDate $scheduleDate;

    protected PmChecksheetPart $part;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pm.review_v2_enabled' => true]);

        $location = Location::query()->create([
            'location_code' => 'LOC-V2-COMPAT',
            'location_name' => 'Area V2 Compat',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'V2-COMPAT-001',
            'machine_name' => 'Mesin V2 Compat',
            'qr_token' => 'qr-v2-compat-001',
            'is_active' => true,
            'lifecycle_status' => 'active',
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator V2 Compat',
            'username' => 'operator.v2.compat',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $this->admin = User::query()->create([
            'name' => 'Admin V2 Compat',
            'username' => 'admin.v2.compat',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'PM-CH-V2-COMPAT',
            'checksheet_name' => 'Checksheet V2 Compat',
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $this->machine->id,
            'created_by' => $this->operator->id,
        ]);

        $this->part = PmChecksheetPart::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'part_name' => 'Part V2 Compat',
            'description' => 'Deskripsi snapshot Part V2',
            'is_active' => true,
        ]);

        // Standard numeric tanpa selection_mode contextual: memaksa kontrak
        // preview non-contextual (skenario B2) tanpa mengubah business flag lain.
        PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'standard_name' => 'Tekanan V2 Compat',
            'description' => 'Deskripsi snapshot Standard V2',
            'input_type' => 'number',
            'target_value' => '2.5',
            'min_value' => '2',
            'max_value' => '3',
            'unit' => 'bar',
            'is_required' => true,
            'is_active' => true,
        ]);

        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $this->scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'scheduled',
        ]);
    }

    /**
     * Skenario 1: Preview numeric non-contextual tanpa snapshot tetap dirender
     * sebagai kontrak non_contextual_v2 dan tidak membuat execution baru.
     */
    public function test_numeric_non_contextual_preview_renders_non_contextual_contract(): void
    {
        config(['pm.executor_v2_enabled' => true]);

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PM/Executor/Show')
                ->where('mode', 'preview')
                ->where('executionContract', 'non_contextual_v2')
                ->where('hasContextual', false)
                ->where('definitionSource', 'master_preview'));

        $this->assertDatabaseCount('pm_executions', 0);
    }

    /**
     * Skenario 2: Draft V2 numeric non-contextual dirender Inertia dengan
     * kontrak penyimpanan contextual_v2, tetapi flag hasContextual=false karena
     * snapshot tidak memuat item contextual (discriminator berbasis data).
     */
    public function test_flag_on_v2_draft_renders_inertia_with_frozen_snapshot_source(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $this->assertNotNull($execution->definition_snapshot_at);
        $this->assertSame('number', $execution->items()->firstOrFail()->input_type_snapshot);

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PM/Executor/Show')
                ->where('mode', 'execution')
                ->where('executionContract', 'non_contextual_v2')
                ->where('hasContextual', false)
                ->where('definitionSource', 'frozen_snapshot')
                ->has('parts', 1)
                ->has('parts.0.standards', 1));
    }

    public function test_new_contextual_start_requires_both_flags(): void
    {
        $this->makeContextualStandard();

        foreach ([[false, false], [false, true], [true, false], [true, true]] as [$executor, $review]) {
            config(['pm.executor_v2_enabled' => $executor, 'pm.review_v2_enabled' => $review]);
            $response = $this->actingAsPrime($this->operator)
                ->post("/pm/executor/{$this->machine->machine_code}/start", [
                    'expected_occurrence_id' => $this->scheduleDate->id,
                ]);

            if ($executor && $review) {
                $response->assertSessionHasNoErrors();
                $this->assertDatabaseCount('pm_executions', 1);
            } else {
                $response->assertSessionHasErrors('machine');
                $this->assertDatabaseCount('pm_executions', 0);
                $this->assertSame('scheduled', $this->scheduleDate->fresh()->status);
            }
        }
    }

    public function test_existing_v2_start_retry_remains_idempotent_with_flags_off(): void
    {
        config(['pm.executor_v2_enabled' => true, 'pm.review_v2_enabled' => true]);
        $this->makeContextualStandard();
        $execution = $this->startV2Execution();
        config(['pm.executor_v2_enabled' => false, 'pm.review_v2_enabled' => false]);

        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start", [
                'expected_occurrence_id' => $this->scheduleDate->id,
            ])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('pm_executions', 1);
        $this->assertSame('in_progress', $execution->fresh()->status);
    }

    /**
     * Skenario 3: Draft contextual V2 (item contextual pada snapshot) dirender
     * Inertia dengan hasContextual=true.
     */
    public function test_flag_on_v2_contextual_draft_reports_has_contextual(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $this->makeContextualStandard();
        $execution = $this->startV2Execution();

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PM/Executor/Show')
                ->where('mode', 'execution')
                ->where('executionContract', 'contextual_v2')
                ->where('hasContextual', true)
                ->where('definitionSource', 'frozen_snapshot')
                ->has('parts', 1)
                ->has('parts.0.standards', 2));
    }

    /**
     * Skenario 4: Draft legacy (Start tanpa expected_occurrence_id) tetap
     * memakai Blade legacy karena tidak memiliki snapshot beku V2.
     */
    public function test_flag_on_legacy_draft_keeps_blade_view(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $execution = $this->startLegacyExecution();
        $this->assertFalse($execution->hasV2Definition());

        config(['pm.executor_v2_enabled' => true]);

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertViewIs('pages.pm.executor');
    }

    public function test_legacy_execution_without_snapshot_keeps_blade_view(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $execution = $this->startLegacyExecution();
        $execution->forceFill(['definition_snapshot_at' => null])->save();
        $revision = $execution->revision;
        config(['pm.executor_v2_enabled' => true]);

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertViewIs('pages.pm.executor');

        $this->assertNull($execution->fresh()->definition_snapshot_at);
        $this->assertSame($revision, $execution->fresh()->revision);
    }

    /**
     * Skenario 5: Flag nonaktif mempertahankan jalur Blade legacy untuk Draft legacy.
     */
    public function test_flag_off_legacy_draft_keeps_blade_view(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $this->startLegacyExecution();

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertViewIs('pages.pm.executor');
    }

    /**
     * Skenario 6: Preview numeric legacy tanpa execution juga tetap memakai Blade
     * agar jalur lama tidak berubah sebelum V2 diaktifkan.
     */
    public function test_flag_off_numeric_preview_keeps_blade_view(): void
    {
        config(['pm.executor_v2_enabled' => false]);

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertViewIs('pages.pm.executor');

        $this->assertDatabaseCount('pm_executions', 0);
    }

    /**
     * Skenario 7: Catatan Standard legacy ditolak oleh guard backend. Frontend
     * menyembunyikan entry point catatan Standard untuk kontrak legacy, sehingga
     * uji ini mendokumentasikan kontrak yang dilindungi service.
     */
    public function test_legacy_draft_rejects_standard_notes_payload(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $execution = $this->startLegacyExecution();
        $item = $execution->items()->firstOrFail();
        $this->assertFalse($item->hasV2Definition());

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => $execution->revision,
                'execution_action' => [],
                'execution_clear' => [],
                'execution_number' => [],
                'execution_contextual' => [],
                'standard_notes' => [(string) $item->id => 'Catatan ilegal untuk legacy'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.standard_notes.0', 'Catatan Standard hanya berlaku untuk item V2.');
    }

    private function startV2Execution(): PmExecution
    {
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start", [
                'expected_occurrence_id' => $this->scheduleDate->id,
            ])
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}");

        $execution = PmExecution::query()->firstOrFail();

        return $execution;
    }

    /**
     * Standard contextual tambahan untuk membuktikan flag hasContextual=true saat
     * snapshot memuat item contextual (discriminator berbasis data snapshot).
     */
    private function makeContextualStandard(): void
    {
        $condition = PmAction::query()->create([
            'action_label' => 'SEHAT V2',
            'category' => 'condition',
            'semantic_code' => 'ok',
            'is_active' => true,
        ]);
        $conditionNg = PmAction::query()->create([
            'action_label' => 'RUSAK V2',
            'category' => 'condition',
            'semantic_code' => 'ng',
            'is_active' => true,
        ]);
        $maintenance = PmAction::query()->create([
            'action_label' => 'PELUMASAN V2',
            'category' => 'maintenance',
            'semantic_code' => null,
            'is_active' => true,
        ]);

        PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'standard_name' => 'Kondisi V2 Compat',
            'description' => 'Standard Condition contextual V2',
            'input_type' => 'action',
            'selection_mode' => 'contextual',
            'is_required' => true,
            'is_active' => true,
        ])->actions()->sync([
            $condition->id => ['position' => 1, 'semantic_code' => 'ok'],
            $conditionNg->id => ['position' => 3, 'semantic_code' => 'ng'],
            $maintenance->id => ['position' => 2, 'semantic_code' => null],
        ]);
    }

    private function startLegacyExecution(): PmExecution
    {
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start")
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}");

        $execution = PmExecution::query()->firstOrFail();
        $this->assertFalse($execution->hasV2Definition());

        return $execution;
    }

    /**
     * Regresi rollout: pertahankan field snake_case untuk Blade flag-off
     * dan sertakan URL agar Vue dapat membuka media setelah diunggah.
     */
    public function test_legacy_part_media_upload_keeps_blade_json_contract(): void
    {
        $execution = $this->startLegacyExecution();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";
        Storage::fake('public');
        Storage::fake('local');

        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id,
                'part_id' => $this->part->id,
                'media_file' => UploadedFile::fake()->image('legacy-part.jpg', 320, 240),
            ])
            ->assertOk()
            ->assertJsonPath('media.id', fn ($id) => is_int($id) && $id > 0)
            ->assertJsonPath('media.file_name', 'legacy-part.jpg')
            ->assertJsonPath('media.file_type', 'photo')
            ->assertJsonPath('media.url', fn ($url) => is_string($url) && $url !== '')
            ->assertJsonMissingPath('media.fileName');

        $this->assertDatabaseHas('pm_execution_media', [
            'pm_execution_id' => $execution->id,
            'pm_checksheet_part_id' => $this->part->id,
            'file_type' => 'photo',
        ]);
    }

    /**
     * Draft legacy (tanpa snapshot beku V2) dirender Blade dan media Part tetap
     * terproyeksi ke view agar dapat ditampilkan.
     */
    public function test_legacy_executor_projects_displayable_part_media(): void
    {
        $execution = $this->startLegacyExecution();
        Storage::fake('public');
        $stored = 'pm-execution-media/proyeksi.jpg';
        Storage::disk('public')->put($stored, 'isi');

        PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'pm_checksheet_part_id' => $this->part->id,
            'part_name_snapshot' => $this->part->part_name,
            'file_type' => 'photo',
            'file_path' => $stored,
            'file_name' => 'proyeksi.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 18,
            'uploaded_by' => $this->operator->id,
        ]);

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertViewIs('pages.pm.executor')
            ->assertViewHas('mediaByPart');
    }

    /**
     * Skenario C lifecycle: numeric non-contextual menjalani Preview → Start →
     * Draft → Resume → Submit → Review. Nilai di luar rentang hanya memicu warning,
     * tidak memblokir Submit maupun membuat Breakdown, dan kontraknya tetap V2
     * penyimpanan dengan hasContextual=false di setiap render Inertia.
     */
    public function test_numeric_non_contextual_lifecycle_warns_without_blocking_and_stays_non_contextual(): void
    {
        config(['pm.executor_v2_enabled' => true, 'pm.review_v2_enabled' => true]);
        $base = "/pm/executor/{$this->machine->machine_code}";

        $execution = $this->startV2Execution();
        $item = $execution->items()->firstOrFail();
        $this->assertFalse($item->isFrozenContextual());

        $this->actingAsPrime($this->operator)
            ->get($base)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('executionContract', 'non_contextual_v2')
                ->where('hasContextual', false));

        // Draft dengan nilai di luar rentang 2–3 bar: warning, bukan penolakan.
        $this->actingAsPrime($this->operator)
            ->post("{$base}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->fresh()->revision,
                'execution_number' => [$item->id => 9],
            ])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertTrue($item->is_warning);
        $this->assertNotNull($item->warning_message);
        $this->assertSame(9.0, (float) $item->number_value);

        // Resume membaca ulang kontrak Inertia yang sama tanpa item contextual.
        $this->actingAsPrime($this->operator)
            ->get($base)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('mode', 'execution')
                ->where('executionContract', 'non_contextual_v2')
                ->where('hasContextual', false)
                ->where('parts.0.standards.0.isWarning', true)
                ->where('parts.0.standards.0.numberValue', '9.00'));

        $this->actingAsPrime($this->operator)
            ->post("{$base}/submit", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->fresh()->revision,
                'execution_number' => [$item->id => 9],
            ])->assertSessionHasNoErrors();

        $this->assertSame('waiting_review', $execution->fresh()->status);
        $this->assertSame(0, Breakdown::query()->count());

        $this->actingAsPrime($this->admin)
            ->get(route('pm-review.show', $execution->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PM/Review/Show'));
    }

    /**
     * Pasangan positif koreksi A: Part note pada execution legacy tetap boleh.
     */
    public function test_legacy_draft_still_accepts_part_note(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $execution = $this->startLegacyExecution();
        $item = $execution->items()->firstOrFail();

        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->fresh()->revision,
                'part_notes' => [$this->part->id => 'Catatan legacy'],
            ])->assertSessionHasNoErrors();

        $this->assertSame('Catatan legacy', $item->fresh()->note);
    }
}
