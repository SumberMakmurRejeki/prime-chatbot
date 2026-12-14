<?php

namespace Tests\Feature\Feature\PM;

use App\Models\Location;
use App\Models\Machine;
use App\Models\PmAction;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmChecksheetPart;
use App\Models\PmChecksheetStandard;
use App\Models\PmExecution;
use App\Models\PmExecutionHistory;
use App\Models\PmExecutionItem;
use App\Models\PmExecutionMedia;
use App\Models\PmExecutionPart;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use App\Services\PM\PmExecutionService;
use App\Services\PM\PmReviewPresenter;
use App\Services\PM\PmReviewService;
use App\Services\Report\ReportPmExportQuery;
use App\Services\Report\ReportPmExportWorker;
use App\Services\Report\ReportPmService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Regresi backend dokumentasi per Part untuk execution baru part_v1.
 *
 * File ini hanya menguji kontrak server: frozen Execution Part, catatan
 * canonical Operator/Admin, media Part, proyeksi backend, dan Report PM.
 * Perilaku execution lama diupayakan tetap terlihat melalui pembanding
 * notes_contract NULL pada fixture yang sama.
 */
class PmExecutionPartDocumentationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected Machine $machine;

    protected PmScheduleDate $scheduleDate;

    protected PmChecksheetPart $bearingPart;

    protected PmChecksheetPart $motorPart;

    protected PmChecksheetStandard $bearingActionStandard;

    protected PmChecksheetStandard $bearingNumberStandard;

    protected PmChecksheetStandard $motorStandard;

    protected PmAction $contextualCondition;

    protected PmAction $contextualMaintenance;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pm.executor_v2_enabled' => true]);
        config(['pm.review_v2_enabled' => true]);
        Storage::fake('public');
        Storage::fake('local');

        $location = Location::query()->create([
            'location_code' => 'LOC-PART',
            'location_name' => 'Area Part',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'PART-001',
            'machine_name' => 'Mesin Part',
            'qr_token' => 'qr-part-001',
            'is_active' => true,
            'lifecycle_status' => 'active',
        ]);

        $this->admin = User::query()->create([
            'name' => 'Admin Part',
            'username' => 'admin.part',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator Part',
            'username' => 'operator.part',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'PM-CH-PART',
            'checksheet_name' => 'Checksheet Part',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $this->machine->id,
            'assigned_at' => now(),
            'created_by' => $this->admin->id,
        ]);

        $this->bearingPart = PmChecksheetPart::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'part_name' => 'Bearing',
            'is_active' => true,
        ]);

        $this->motorPart = PmChecksheetPart::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'part_name' => 'Motor',
            'is_active' => true,
        ]);

        $this->bearingActionStandard = PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->bearingPart->id,
            'standard_name' => 'Kondisi Bearing',
            'input_type' => 'action',
            'action_options' => ['OK', 'GANTI'],
            'is_required' => true,
            'is_active' => true,
        ]);

        $this->bearingNumberStandard = PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->bearingPart->id,
            'standard_name' => 'Suhu Bearing',
            'input_type' => 'number',
            'target_value' => 70,
            'unit' => 'C',
            'is_required' => true,
            'is_active' => true,
        ]);

        $this->motorStandard = PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->motorPart->id,
            'standard_name' => 'Kondisi Motor',
            'input_type' => 'action',
            'action_options' => ['OK', 'REPAIR'],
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
            'created_by' => $this->admin->id,
        ]);

        $this->scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'scheduled',
        ]);
    }

    public function test_v2_start_freezes_distinct_execution_parts_and_assigns_every_item(): void
    {
        // Preview tidak boleh membuat Execution Part sebelum Start canonical.
        app(PmExecutionService::class)->getExecutorContext($this->machine, true);
        $this->assertDatabaseCount('pm_execution_parts', 0);
        $this->assertDatabaseCount('pm_executions', 0);

        $execution = $this->startPartExecution();

        $this->assertSame(PmExecution::NOTES_CONTRACT_PART, $execution->notes_contract);
        $this->assertTrue($execution->usesPartDocumentation());
        $this->assertSame(2, $execution->parts()->count());
        $this->assertSame(
            [$this->bearingPart->id, $this->motorPart->id],
            $execution->parts()->orderBy('position')->pluck('part_id_snapshot')->map(fn ($id): int => (int) $id)->all(),
        );
        $this->assertSame(3, $execution->items()->count());
        $this->assertSame(0, $execution->items()->whereNull('pm_execution_part_id')->count());

        $bearingItems = PmExecutionItem::query()
            ->where('pm_execution_id', $execution->id)
            ->where('pm_checksheet_part_id', $this->bearingPart->id)
            ->get();
        $this->assertSame(2, $bearingItems->count());
        $this->assertSame(1, $bearingItems->pluck('pm_execution_part_id')->unique()->count());

        // Snapshot Part tidak mengikuti perubahan nama master setelah Start.
        $this->bearingPart->forceFill(['part_name' => 'Bearing Diganti'])->save();
        $this->assertSame('Bearing', $execution->fresh()->parts()->where('part_id_snapshot', $this->bearingPart->id)->value('part_name_snapshot'));
    }

    public function test_schema_rejects_duplicate_part_and_cross_execution_attachment(): void
    {
        $execution = $this->startPartExecution();
        $executionPart = $execution->parts()->where('part_id_snapshot', $this->bearingPart->id)->firstOrFail();

        try {
            $execution->parts()->create([
                'part_id_snapshot' => $this->bearingPart->id,
                'part_name_snapshot' => 'Bearing Duplikat',
                'position' => 99,
            ]);
            $this->fail('Duplicate part_id_snapshot pada execution yang sama harus ditolak.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $otherScheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $this->scheduleDate->pm_schedule_id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->addDay()->toDateString(),
            'status' => 'scheduled',
        ]);
        $otherExecution = PmExecution::query()->create([
            'pm_schedule_date_id' => $otherScheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
            'notes_contract' => PmExecution::NOTES_CONTRACT_PART,
        ]);

        try {
            PmExecutionItem::query()->create([
                'pm_execution_id' => $otherExecution->id,
                'pm_execution_part_id' => $executionPart->id,
                'pm_checksheet_part_id' => $this->bearingPart->id,
                'pm_checksheet_standard_id' => $this->bearingActionStandard->id,
                'part_name_snapshot' => 'Bearing',
                'standard_name_snapshot' => 'Kondisi Bearing',
                'input_type_snapshot' => 'action',
            ]);
            $this->fail('Item tidak boleh menempel ke Execution Part milik execution lain.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            PmExecutionMedia::query()->create([
                'pm_execution_id' => $otherExecution->id,
                'pm_execution_part_id' => $executionPart->id,
                'file_type' => 'photo',
                'file_path' => 'pm-execution-media/cross.jpg',
                'original_file_path' => 'pm-execution-media/cross.jpg',
                'file_name' => 'cross.jpg',
                'mime_type' => 'image/jpeg',
                'file_size' => 1,
                'original_file_size' => 1,
                'compressed_file_size' => 1,
            ]);
            $this->fail('Media tidak boleh menempel ke Execution Part milik execution lain.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_operator_draft_and_submit_persist_sparse_canonical_part_notes_without_touching_results(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $motorPart = $this->executionPartFor($execution, $this->motorPart);
        $actionItemId = $this->itemIdFor($execution, $this->bearingActionStandard);
        $numberItemId = $this->itemIdFor($execution, $this->bearingNumberStandard);
        $motorItemId = $this->itemIdFor($execution, $this->motorStandard);
        $code = $this->machine->machine_code;

        $this->actingAsPrime($this->operator)
            ->from("/pm/executor/{$code}")
            ->post("/pm/executor/{$code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->revision,
                'execution_action' => [$actionItemId => 'OK', $motorItemId => 'OK'],
                'execution_number' => [$numberItemId => 65],
                'part_notes' => [
                    $bearingPart->id => '  Catatan Bearing  ',
                    $motorPart->id => 'Catatan Motor',
                ],
            ])
            ->assertRedirect("/pm/executor/{$code}")
            ->assertSessionHasNoErrors();

        $this->assertSame('Catatan Bearing', $bearingPart->fresh()->note);
        $this->assertSame('Catatan Motor', $motorPart->fresh()->note);
        $this->assertNull(PmExecutionItem::query()->findOrFail($actionItemId)->note);
        $this->assertSame('OK', PmExecutionItem::query()->findOrFail($actionItemId)->action_value);
        $this->assertSame(1, $this->historyCount($execution, 'Catatan Part [EP'.$bearingPart->id.'] Bearing'));

        $executionRevision = (int) $execution->fresh()->revision;

        // Sparse payload: hanya Motor yang berubah; Bearing tetap utuh.
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => $executionRevision,
                'execution_action' => [$actionItemId => 'OK', $motorItemId => 'OK'],
                'execution_number' => [$numberItemId => 65],
                'part_notes' => [$motorPart->id => null],
            ])
            ->assertRedirect("/pm/executor/{$code}")
            ->assertSessionHasNoErrors();

        $this->assertSame('Catatan Bearing', $bearingPart->fresh()->note);
        $this->assertNull($motorPart->fresh()->note);

        // Submit mempertahankan hasil Standard dan catatan Part yang tersimpan.
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$code}/submit", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->fresh()->revision,
                'execution_action' => [$actionItemId => 'OK', $motorItemId => 'OK'],
                'execution_number' => [$numberItemId => 65],
            ])
            ->assertRedirect("/machines/{$code}")
            ->assertSessionHasNoErrors();

        $this->assertSame('waiting_review', $execution->fresh()->status);
        $this->assertSame('Catatan Bearing', $bearingPart->fresh()->note);
        $this->assertNull($motorPart->fresh()->note);
        $this->assertSame('OK', PmExecutionItem::query()->findOrFail($actionItemId)->action_value);
    }

    public function test_operator_rejects_standard_notes_foreign_part_and_non_text_part_note(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $bearingPart->forceFill(['note' => 'Tersimpan'])->save();
        $itemId = $this->itemIdFor($execution, $this->bearingActionStandard);
        $code = $this->machine->machine_code;

        $this->actingAsPrime($this->operator)
            ->from("/pm/executor/{$code}")
            ->post("/pm/executor/{$code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->revision,
                'execution_action' => [$itemId => 'OK'],
                'standard_notes' => [$itemId => 'Catatan Standard lama'],
            ])
            ->assertRedirect("/pm/executor/{$code}")
            ->assertSessionHasErrors('standard_notes');
        $this->assertSame('Tersimpan', $bearingPart->fresh()->note);
        $this->assertSame(0, (int) $execution->fresh()->revision);

        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => 0,
                'execution_action' => [$itemId => 'OK'],
                'part_notes' => [999999 => 'Asing'],
            ])
            ->assertRedirect("/pm/executor/{$code}")
            ->assertSessionHasErrors('part_notes.999999');
        $this->assertSame('Tersimpan', $bearingPart->fresh()->note);

        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => 0,
                'execution_action' => [$itemId => 'OK'],
                'part_notes' => [$bearingPart->id => ['array']],
            ])
            ->assertRedirect("/pm/executor/{$code}")
            ->assertSessionHasErrors("part_notes.{$bearingPart->id}");
        $this->assertSame('Tersimpan', $bearingPart->fresh()->note);
        $this->assertSame(0, (int) $execution->fresh()->revision);
    }

    public function test_part_media_upload_is_part_owned_and_rejects_legacy_identity_on_part_contract(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $itemId = $this->itemIdFor($execution, $this->bearingActionStandard);

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $bearingPart->id,
                'media_file' => UploadedFile::fake()->image('bearing.jpg', 320, 240),
            ])
            ->assertOk()
            ->assertJsonPath('executionPartId', $bearingPart->id)
            ->assertJsonPath('media.fileName', 'bearing.jpg');
        $this->assertSame('Bearing', PmExecutionMedia::query()->where('pm_execution_part_id', $bearingPart->id)->value('part_name_snapshot'));

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $bearingPart->id,
                'media_file' => UploadedFile::fake()->image('bearing-2.jpg', 320, 240),
            ])
            ->assertOk();

        $this->assertSame(2, PmExecutionMedia::query()->where('pm_execution_part_id', $bearingPart->id)->count());
        $this->assertSame(0, PmExecutionMedia::query()->whereNotNull('pm_execution_item_id')->count());
        $this->assertSame(0, PmExecutionMedia::query()->whereNotNull('pm_checksheet_part_id')->count());

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_item_id' => $itemId,
                'media_file' => UploadedFile::fake()->image('legacy-item.jpg', 320, 240),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('execution_part_id');
        $this->assertSame(2, PmExecutionMedia::query()->count());

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $bearingPart->id,
                'media_file' => UploadedFile::fake()->create('animasi.gif', 1, 'image/gif'),
            ])
            ->assertStatus(422);
        $this->assertSame(2, PmExecutionMedia::query()->count());
    }

    public function test_admin_part_correction_is_canonical_sparse_and_preserves_results(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $motorPart = $this->executionPartFor($execution, $this->motorPart);
        $bearingPart->forceFill(['note' => 'Catatan Bearing lama'])->save();
        $motorPart->forceFill(['note' => 'Catatan Motor tetap'])->save();
        $actionItemId = $this->itemIdFor($execution, $this->bearingActionStandard);
        $this->submitPartExecution($execution);
        $execution = $execution->fresh();
        $revision = (int) $execution->revision;
        $historyBefore = PmExecutionHistory::query()->where('pm_execution_id', $execution->id)->count();

        app(PmReviewService::class)->update(
            request: $this->reviewRequest(),
            execution: $execution,
            admin: $this->admin,
            payload: [
                'part_notes' => [$bearingPart->id => 'Koreksi Bearing Admin'],
                'change_note' => 'Koreksi catatan Part.',
            ],
            expectedRevision: $revision,
        );

        $this->assertSame('Koreksi Bearing Admin', $bearingPart->fresh()->note);
        $this->assertSame('Catatan Motor tetap', $motorPart->fresh()->note);
        $this->assertSame($revision + 1, (int) $execution->fresh()->revision);
        $this->assertSame($historyBefore + 1, PmExecutionHistory::query()->where('pm_execution_id', $execution->id)->count());
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $execution->id,
            'field_name' => 'Catatan Part [EP'.$bearingPart->id.'] Bearing',
            'old_value' => 'Catatan Bearing lama',
            'new_value' => 'Koreksi Bearing Admin',
            'change_note' => 'Koreksi catatan Part.',
        ]);
        $this->assertSame('OK', PmExecutionItem::query()->findOrFail($actionItemId)->action_value);
    }

    public function test_admin_rejects_standard_notes_and_foreign_part_without_revision_or_history(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $bearingPart->forceFill(['note' => 'Tersimpan'])->save();
        $this->submitPartExecution($execution);
        $execution = $execution->fresh();
        $revision = (int) $execution->revision;
        $historyBefore = PmExecutionHistory::query()->where('pm_execution_id', $execution->id)->count();
        $itemId = $this->itemIdFor($execution, $this->bearingActionStandard);

        try {
            app(PmReviewService::class)->update(
                request: $this->reviewRequest(),
                execution: $execution,
                admin: $this->admin,
                payload: [
                    'standard_notes' => [$itemId => 'Catatan Standard lama'],
                    'change_note' => 'Standard note pada part_v1.',
                ],
                expectedRevision: $revision,
            );
            $this->fail('Standard note harus ditolak pada kontrak part_v1.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('standard_notes', $exception->errors());
        }

        try {
            app(PmReviewService::class)->update(
                request: $this->reviewRequest(),
                execution: $execution->fresh(),
                admin: $this->admin,
                payload: [
                    'part_notes' => [999999 => 'Asing'],
                    'change_note' => 'Part asing.',
                ],
                expectedRevision: $revision,
            );
            $this->fail('Execution Part asing harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('part_notes.999999', $exception->errors());
        }

        $this->assertSame('Tersimpan', $bearingPart->fresh()->note);
        $this->assertSame($revision, (int) $execution->fresh()->revision);
        $this->assertSame($historyBefore, PmExecutionHistory::query()->where('pm_execution_id', $execution->id)->count());
    }

    public function test_review_presenter_projects_part_contract_note_media_and_capabilities(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $bearingPart->forceFill(['note' => 'Catatan Bearing canonical'])->save();
        PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'pm_execution_part_id' => $bearingPart->id,
            'part_name_snapshot' => 'Bearing',
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/bearing-presenter.jpg',
            'original_file_path' => 'pm-execution-media/bearing-presenter.jpg',
            'file_name' => 'bearing-presenter.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
            'original_file_size' => 10,
            'compressed_file_size' => 10,
        ]);

        $projected = PmReviewPresenter::show(app(PmReviewService::class)->findOrFail($execution->id));

        $this->assertSame('part_v1', $projected['execution']['notesContract']);
        $bearing = collect($projected['parts'])->firstWhere('executionPartId', $bearingPart->id);
        $this->assertNotNull($bearing);
        $this->assertSame((string) $bearingPart->id, $bearing['key']);
        $this->assertSame($this->bearingPart->id, $bearing['partId']);
        $this->assertSame('Catatan Bearing canonical', $bearing['partNote']);
        $this->assertCount(1, $bearing['historicalMedia']);
        $this->assertSame('Bearing', $bearing['historicalMedia'][0]['part_name_snapshot'] ?? $bearing['historicalMedia'][0]['partNameSnapshot'] ?? 'Bearing');
        $standard = $bearing['standards'][0];
        $this->assertFalse($standard['canManageStandardNotes']);
        $this->assertTrue($standard['canManagePartDocumentation']);
        $this->assertTrue($standard['canUploadPartMedia']);
    }

    public function test_review_edit_projects_canonical_part_media_once_per_part(): void
    {
        // Fixture mengikuti pola upload existing: Bearing menerima dua foto
        // Part dan Motor menerima satu video Part sebelum execution Submit.
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $motorPart = $this->executionPartFor($execution, $this->motorPart);

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $bearingPart->id,
                'media_file' => UploadedFile::fake()->image('bearing-one.jpg', 320, 240),
            ])
            ->assertOk();
        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $bearingPart->id,
                'media_file' => UploadedFile::fake()->image('bearing-two.jpg', 320, 240),
            ])
            ->assertOk();
        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $motorPart->id,
                'media_file' => UploadedFile::fake()->create('motor.webm', 1024, 'video/webm'),
            ])
            ->assertOk();

        $bearingMediaIds = PmExecutionMedia::query()
            ->where('pm_execution_id', $execution->id)
            ->where('pm_execution_part_id', $bearingPart->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $motorMediaId = (int) PmExecutionMedia::query()
            ->where('pm_execution_id', $execution->id)
            ->where('pm_execution_part_id', $motorPart->id)
            ->value('id');

        $this->submitPartExecution($execution);
        $execution = $execution->fresh();
        $revisionBefore = (int) $execution->revision;
        $mediaCountBefore = PmExecutionMedia::query()->where('pm_execution_id', $execution->id)->count();

        // Route publik Edit wajib membawa media canonical yang sama dengan
        // Detail, tepat satu kali pada level Part dan tidak pada Standard.
        $editResponse = $this->actingAsPrime($this->admin)->get(route('pm-review.edit', $execution->id));
        $editProps = $editResponse->viewData('page')['props'];
        $bearing = collect($editProps['parts'])->firstWhere('executionPartId', $bearingPart->id);
        $motor = collect($editProps['parts'])->firstWhere('executionPartId', $motorPart->id);

        $this->assertNotNull($bearing);
        $this->assertNotNull($motor);
        $this->assertArrayHasKey('historicalMedia', $bearing);
        $this->assertArrayHasKey('historicalMedia', $motor);
        $this->assertEqualsCanonicalizing(
            $bearingMediaIds,
            array_column($bearing['historicalMedia'] ?? [], 'id'),
        );
        $this->assertSame([$motorMediaId], array_column($motor['historicalMedia'] ?? [], 'id'));
        $this->assertSame(
            [],
            collect($bearing['standards'])->flatMap(
                fn (array $standard): array => $standard['media'] ?? [],
            )->all(),
        );
        $this->assertSame(
            [],
            collect($motor['standards'])->flatMap(
                fn (array $standard): array => $standard['media'] ?? [],
            )->all(),
        );

        $showProps = $this->actingAsPrime($this->admin)
            ->get(route('pm-review.show', $execution->id))
            ->viewData('page')['props'];
        $showBearing = collect($showProps['parts'])->firstWhere('executionPartId', $bearingPart->id);
        $showMotor = collect($showProps['parts'])->firstWhere('executionPartId', $motorPart->id);
        $this->assertEqualsCanonicalizing(
            array_column($bearing['historicalMedia'], 'id'),
            array_column($showBearing['historicalMedia'] ?? [], 'id'),
        );
        $this->assertEqualsCanonicalizing(
            array_column($motor['historicalMedia'], 'id'),
            array_column($showMotor['historicalMedia'] ?? [], 'id'),
        );

        // Membuka Edit bersifat read-only terhadap hasil pemeriksaan.
        $this->assertSame('waiting_review', $execution->fresh()->status);
        $this->assertSame($revisionBefore, (int) $execution->fresh()->revision);
        $this->assertSame($mediaCountBefore, PmExecutionMedia::query()->where('pm_execution_id', $execution->id)->count());
    }

    public function test_part_v1_contextual_part_note_can_be_saved_and_corrected(): void
    {
        // Definisi contextual dibuat sebelum Start agar snapshot beku valid.
        // Satu Part Bearing memuat Standard contextual dan numeric sekaligus.
        $this->makeContextualBearingDefinition();
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $motorPart = $this->executionPartFor($execution, $this->motorPart);
        $motorPart->forceFill(['note' => 'Catatan Motor tetap'])->save();

        $contextualItem = $execution->items()
            ->where('pm_checksheet_standard_id', $this->bearingActionStandard->id)
            ->firstOrFail();
        $numberItem = $execution->items()
            ->where('pm_checksheet_standard_id', $this->bearingNumberStandard->id)
            ->firstOrFail();
        $motorItemId = $this->itemIdFor($execution, $this->motorStandard);
        $code = $this->machine->machine_code;

        $this->assertTrue($contextualItem->isFrozenContextual());
        $this->assertNull($contextualItem->note);
        $this->assertNull($contextualItem->standard_note);
        $this->assertSame($bearingPart->id, $contextualItem->pm_execution_part_id);
        $this->assertSame($bearingPart->id, $numberItem->pm_execution_part_id);

        // Draft Operator menyimpan satu catatan Part bersama untuk Part campuran.
        $this->actingAsPrime($this->operator)
            ->from("/pm/executor/{$code}")
            ->post("/pm/executor/{$code}/draft", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->fresh()->revision,
                'part_notes' => [$bearingPart->id => '  Bearing bergetar  '],
                'execution_contextual' => [$contextualItem->id => [
                    'condition_action_id' => $this->contextualCondition->id,
                    'maintenance' => ['state' => 'performed', 'action_ids' => [$this->contextualMaintenance->id]],
                ]],
                'execution_number' => [$numberItem->id => 70],
            ])
            ->assertRedirect("/pm/executor/{$code}")
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('pm_execution_parts', [
            'id' => $bearingPart->id,
            'pm_execution_id' => $execution->id,
            'note' => 'Bearing bergetar',
        ]);
        $this->assertSame('Bearing bergetar', $bearingPart->fresh()->note);
        $this->assertNull($contextualItem->fresh()->note);
        $this->assertNull($contextualItem->fresh()->standard_note);
        $this->assertSame('performed', $contextualItem->fresh()->maintenance_state);
        $this->assertSame(1, $this->historyCount($execution, 'Catatan Part [EP'.$bearingPart->id.'] Bearing'));

        // Resume memproyeksikan catatan canonical yang sama untuk kedua item.
        $context = app(PmExecutionService::class)->getExecutorContext($this->machine, true);
        $bearingContext = collect($context['parts'])->firstWhere('name', 'Bearing') ?? [];
        $this->assertSame('part_v1', $context['identity']['execution']['notes_contract'] ?? null);
        $this->assertSame('Bearing bergetar', $bearingContext['note'] ?? null);
        $this->assertSame((string) $bearingPart->id, $bearingContext['note_key'] ?? null);
        // Grouping executor menghapus kunci note per item; catatan Part
        // canonical tersedia satu kali pada level Part (note + note_key).
        $this->assertArrayNotHasKey('note', $bearingContext['items'][0]);
        $this->assertCount(2, $bearingContext['items'] ?? []);

        // Submit contextual valid mempertahankan hasil dan catatan Part.
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$code}/submit", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->fresh()->revision,
                'execution_contextual' => [$contextualItem->id => [
                    'condition_action_id' => $this->contextualCondition->id,
                    'maintenance' => ['state' => 'none'],
                ]],
                'execution_number' => [$numberItem->id => 70],
                'execution_action' => [$motorItemId => 'OK'],
            ])
            ->assertRedirect("/machines/{$code}")
            ->assertSessionHasNoErrors();

        $execution = $execution->fresh();
        $revision = (int) $execution->revision;
        $this->assertSame('waiting_review', $execution->status);
        $this->assertSame('Bearing bergetar', $bearingPart->fresh()->note);
        $this->assertSame(70.0, (float) $numberItem->fresh()->number_value);
        $this->assertFalse($contextualItem->fresh()->is_warning);

        // Review juga memproyeksikan catatan canonical Part campuran.
        $projection = PmReviewPresenter::edit(app(PmReviewService::class)->findForEdit($execution->id));
        $bearingProjection = collect($projection['parts'])->firstWhere('name', 'Bearing') ?? [];
        $this->assertSame('part_v1', $projection['execution']['notesContract'] ?? null);
        $this->assertSame('Bearing bergetar', $bearingProjection['partNote'] ?? null);
        $this->assertSame($bearingPart->id, $bearingProjection['executionPartId'] ?? null);

        // Admin mengoreksi catatan Part contextual pada waiting_review.
        app(PmReviewService::class)->update(
            request: $this->reviewRequest(),
            execution: $execution,
            admin: $this->admin,
            payload: [
                'part_notes' => [$bearingPart->id => 'Bearing perlu diperiksa'],
                'change_note' => 'Koreksi hasil pemeriksaan',
            ],
            expectedRevision: $revision,
        );

        $this->assertSame('Bearing perlu diperiksa', $bearingPart->fresh()->note);
        $this->assertSame('Catatan Motor tetap', $motorPart->fresh()->note);
        $this->assertSame($revision + 1, (int) $execution->fresh()->revision);
        $this->assertDatabaseHas('pm_execution_history', [
            'pm_execution_id' => $execution->id,
            'field_name' => 'Catatan Part [EP'.$bearingPart->id.'] Bearing',
            'old_value' => 'Bearing bergetar',
            'new_value' => 'Bearing perlu diperiksa',
            'change_note' => 'Koreksi hasil pemeriksaan',
        ]);
        $this->assertNull($contextualItem->fresh()->note);
        $this->assertNull($contextualItem->fresh()->standard_note);
    }

    public function test_report_pm_screen_and_export_read_canonical_note_without_changing_item_rows(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        $bearingPart->forceFill(['note' => 'Catatan Bearing report'])->save();

        $reportService = app(ReportPmService::class);
        $rows = $reportService->exportRows(['machine_id' => $this->machine->id]);

        $screenRows = $rows->where('execution_id', $execution->id)->values();
        $this->assertCount(3, $screenRows);
        $this->assertSame(
            ['Catatan Bearing report', 'Catatan Bearing report', null],
            $screenRows->map(fn ($row): ?string => $row->operator_note)->all(),
        );

        $screen = app(ReportPmService::class)->list(['machine_id' => $this->machine->id]);
        $screenExecution = $screen['rows']->where('execution_id', $execution->id)->first();
        $this->assertNotNull($screenExecution);
        $bearingHierarchy = collect($screenExecution->execution_child_parts)
            ->firstWhere('name', 'Bearing');
        $this->assertNotNull($bearingHierarchy);
        $this->assertSame('Catatan Bearing report', $bearingHierarchy['note'] ?? null);
        $this->assertSame(2, collect($bearingHierarchy['items'])->count());

        $exportRows = app(ReportPmExportQuery::class)->detailPage($execution->id, null, 50);
        $this->assertCount(3, $exportRows);
        $this->assertSame(
            ['Catatan Bearing report', 'Catatan Bearing report', null],
            collect($exportRows)->map(fn ($row): ?string => $row->operator_note)->all(),
        );
        $this->assertContains('pm_execution_parts', ReportPmExportWorker::SNAPSHOT_TABLES);
    }

    public function test_legacy_execution_keeps_previous_projection_and_standard_note_access(): void
    {
        $legacyExecution = $this->createLegacyExecution();
        $standard = PmReviewPresenter::edit(app(PmReviewService::class)->findForEdit($legacyExecution->id))['parts'][0]['standards'][0];

        $projected = PmReviewPresenter::edit(app(PmReviewService::class)->findForEdit($legacyExecution->id));
        $this->assertSame('previous', $projected['execution']['notesContract']);
        $this->assertSame('Catatan historis item', $projected['parts'][0]['partNote']);
        $this->assertTrue($standard['canManageStandardNotes']);
        $this->assertFalse($standard['canManagePartDocumentation']);
        $this->assertFalse($standard['canUploadPartMedia']);
        $this->assertNull($legacyExecution->fresh()->notes_contract);
        $this->assertFalse($legacyExecution->fresh()->usesPartDocumentation());
    }

    public function test_execution_delete_cascades_parts_items_and_media_without_fk_block(): void
    {
        $execution = $this->startPartExecution();
        $bearingPart = $this->executionPartFor($execution, $this->bearingPart);
        PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'pm_execution_part_id' => $bearingPart->id,
            'part_name_snapshot' => 'Bearing',
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/delete.jpg',
            'original_file_path' => 'pm-execution-media/delete.jpg',
            'file_name' => 'delete.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
            'original_file_size' => 10,
            'compressed_file_size' => 10,
        ]);

        // Status execution hanya in_progress/waiting_review/approved dan semuanya
        // protected pada PmReviewService::delete(); cascade yang dipakai service
        // tersebut adalah forceDelete(), jadi jalur itulah yang diverifikasi di sini.
        $execution->forceDelete();
        $this->assertDatabaseMissing('pm_execution_parts', ['pm_execution_id' => $execution->id]);
        $this->assertDatabaseMissing('pm_execution_items', ['pm_execution_id' => $execution->id]);
        $this->assertDatabaseMissing('pm_execution_media', ['pm_execution_id' => $execution->id]);
    }

    private function makeContextualBearingDefinition(): void
    {
        // Samakan fixture dengan pola PmExecutorTest: action contextual
        // membutuhkan satu kondisi sehat, satu kondisi NG, dan satu tindakan.
        $this->contextualCondition = PmAction::query()->create([
            'action_label' => 'SEHAT',
            'category' => PmAction::CATEGORY_CONDITION,
            'semantic_code' => null,
            'is_active' => true,
        ]);
        $conditionNg = PmAction::query()->create([
            'action_label' => 'RUSAK',
            'category' => PmAction::CATEGORY_CONDITION,
            'semantic_code' => null,
            'is_active' => true,
        ]);
        $this->contextualMaintenance = PmAction::query()->create([
            'action_label' => 'PELUMASAN',
            'category' => PmAction::CATEGORY_MAINTENANCE,
            'semantic_code' => null,
            'is_active' => true,
        ]);

        $this->bearingActionStandard->forceFill(['selection_mode' => 'contextual'])->save();
        $this->bearingActionStandard->actions()->sync([
            $this->contextualCondition->id => ['position' => 1, 'semantic_code' => 'ok'],
            $this->contextualMaintenance->id => ['position' => 2, 'semantic_code' => null],
            $conditionNg->id => ['position' => 3, 'semantic_code' => 'ng'],
        ]);
    }

    private function startPartExecution(): PmExecution
    {
        $this->actingAsPrime($this->operator)
            ->from("/pm/executor/{$this->machine->machine_code}")
            ->post("/pm/executor/{$this->machine->machine_code}/start", [
                'expected_occurrence_id' => $this->scheduleDate->id,
            ])
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}")
            ->assertSessionHasNoErrors();

        return PmExecution::query()->firstOrFail();
    }

    private function submitPartExecution(PmExecution $execution): void
    {
        $execution = $execution->fresh();
        $payload = [
            'execution_id' => $execution->id,
            'expected_revision' => (int) $execution->revision,
            'execution_action' => [
                $this->itemIdFor($execution, $this->bearingActionStandard) => 'OK',
                $this->itemIdFor($execution, $this->motorStandard) => 'OK',
            ],
            'execution_number' => [
                $this->itemIdFor($execution, $this->bearingNumberStandard) => 65,
            ],
        ];

        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/submit", $payload)
            ->assertRedirect("/machines/{$this->machine->machine_code}")
            ->assertSessionHasNoErrors();
    }

    private function executionPartFor(PmExecution $execution, PmChecksheetPart $part): PmExecutionPart
    {
        return $execution->parts()->where('part_id_snapshot', $part->id)->firstOrFail();
    }

    private function itemIdFor(PmExecution $execution, PmChecksheetStandard $standard): int
    {
        return (int) $execution->items()
            ->where('pm_checksheet_standard_id', $standard->id)
            ->value('id');
    }

    private function historyCount(PmExecution $execution, string $fieldName): int
    {
        return PmExecutionHistory::query()
            ->where('pm_execution_id', $execution->id)
            ->where('field_name', $fieldName)
            ->count();
    }

    private function createLegacyExecution(): PmExecution
    {
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $this->scheduleDate->pm_schedule_id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->addDay()->toDateString(),
            'status' => 'waiting_review',
        ]);

        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'waiting_review',
            'started_at' => now()->subHour(),
            'submitted_at' => now()->subMinutes(10),
            'notes_contract' => null,
        ]);

        PmExecutionItem::query()->create([
            'pm_execution_id' => $execution->id,
            'pm_checksheet_part_id' => $this->bearingPart->id,
            'pm_checksheet_standard_id' => $this->bearingActionStandard->id,
            'part_name_snapshot' => 'Bearing',
            'standard_name_snapshot' => 'Kondisi Bearing',
            'input_type_snapshot' => 'action',
            'action_options_snapshot' => ['OK', 'GANTI'],
            'action_value' => 'OK',
            'is_warning' => false,
            'note' => 'Catatan historis item',
            'standard_note' => 'Catatan Standard historis',
        ]);

        return $execution;
    }

    private function reviewRequest(): Request
    {
        $request = Request::create('/', 'GET');
        $request->setLaravelSession(app('session.store'));

        return $request;
    }
}
