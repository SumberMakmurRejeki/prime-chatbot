<?php

namespace Tests\Feature\Feature\PM;

use App\Models\Location;
use App\Models\Machine;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmChecksheetPart;
use App\Models\PmChecksheetStandard;
use App\Models\PmExecution;
use App\Models\PmExecutionMedia;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use App\Services\PM\PmExecutionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PmExecutorV2MediaGateTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected Machine $machine;

    protected PmScheduleDate $scheduleDate;

    protected PmChecksheetPart $part;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $location = Location::query()->create([
            'location_code' => 'LOC-V2-MEDIA',
            'location_name' => 'Area V2 Media',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'V2-MEDIA-001',
            'machine_name' => 'Mesin V2 Media',
            'qr_token' => 'qr-v2-media-001',
            'is_active' => true,
            'lifecycle_status' => 'active',
        ]);

        $this->admin = User::query()->create([
            'name' => 'Admin V2 Media',
            'username' => 'admin.v2.media',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator V2 Media',
            'username' => 'operator.v2.media',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'PM-CH-V2-MEDIA',
            'checksheet_name' => 'Checksheet V2 Media',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $this->machine->id,
            'created_by' => $this->admin->id,
        ]);

        $this->part = PmChecksheetPart::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'part_name' => 'Part V2 Media',
            'is_active' => true,
        ]);

        PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'standard_name' => 'Kondisi V2 Media',
            'input_type' => 'action',
            'action_options' => ['OK', 'NG'],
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

    public function test_upload_storage_false_creates_no_media_row_or_file(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();

        $diskMock = \Mockery::mock();
        $diskMock->shouldReceive('putFileAs')->once()->andReturnFalse();
        Storage::shouldReceive('disk')->andReturn($diskMock);

        $this->actingAs($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'part_id' => $this->part->id,
                'media_file' => UploadedFile::fake()->image('gagal-store.jpg', 320, 240),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.media_file.0', 'File media gagal disimpan.');

        $this->assertDatabaseCount('pm_execution_media', 0);
    }

    public function test_upload_persistence_failure_removes_new_file_and_keeps_unrelated_files(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        Storage::disk('public')->put('pm-execution-media/unrelated.jpg', 'existing');
        PmExecutionMedia::creating(function (): void {
            throw new \RuntimeException('Simulasi kegagalan persistence media.');
        });

        try {
            $this->withoutExceptionHandling();
            try {
                $this->uploadV2Media($execution);
                $this->fail('Kegagalan persistence media harus dilempar kembali.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Simulasi kegagalan persistence', $exception->getMessage());
            }
        } finally {
            PmExecutionMedia::flushEventListeners();
        }

        $this->assertDatabaseCount('pm_execution_media', 0);
        $this->assertSame(
            ['pm-execution-media/unrelated.jpg'],
            Storage::disk('public')->files('pm-execution-media'),
        );
    }

    public function test_outer_transaction_failure_after_store_cleans_new_file_and_rolls_back_row(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        Storage::disk('public')->put('pm-execution-media/unrelated-outer.jpg', 'existing');
        $realService = app(PmExecutionService::class);

        $service = \Mockery::mock(PmExecutionService::class)->makePartial();
        $service->shouldReceive('withCanonicalInProgressExecution')
            ->andReturnUsing(function (Machine $machine, ?int $expectedId, \Closure $callback) use ($realService): mixed {
                return DB::transaction(function () use ($realService, $machine, $callback): mixed {
                    $callback($realService->requireExistingInProgressExecution($machine));

                    throw new \RuntimeException('Simulasi kegagalan commit transaksi luar.');
                });
            });
        $this->app->instance(PmExecutionService::class, $service);

        $this->withoutExceptionHandling();
        try {
            $this->uploadV2Media($execution);
            $this->fail('Kegagalan transaksi luar harus dilempar kembali.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Simulasi kegagalan commit', $exception->getMessage());
        }

        $this->assertDatabaseCount('pm_execution_media', 0);
        $this->assertSame(
            ['pm-execution-media/unrelated-outer.jpg'],
            Storage::disk('public')->files('pm-execution-media'),
        );
    }

    public function test_gate_disabled_rejects_v2_start_but_legacy_start_still_works(): void
    {
        config(['pm.executor_v2_enabled' => false]);

        $this->from("/pm/executor/{$this->machine->machine_code}")
            ->actingAs($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start", [
                'expected_occurrence_id' => $this->scheduleDate->id,
            ])
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}")
            ->assertSessionHasErrors('machine');

        $this->assertDatabaseCount('pm_executions', 0);

        // Workflow legacy tanpa expected_occurrence_id tetap boleh dimulai.
        $this->actingAs($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start")
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}");

        $execution = PmExecution::query()->firstOrFail();
        $this->assertFalse($execution->hasV2Definition());
    }

    public function test_v2_media_upload_requires_execution_id_and_rejects_stale_identity(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";

        $this->actingAs($this->operator)
            ->postJson($uploadUrl, [
                'part_id' => $this->part->id,
                'media_file' => UploadedFile::fake()->image('tanpa-execution.jpg', 320, 240),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.execution_id.0', 'Identitas execution wajib dikirim untuk media PM V2.');

        $this->assertDatabaseCount('pm_execution_media', 0);

        $this->actingAs($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id + 1,
                'part_id' => $this->part->id,
                'media_file' => UploadedFile::fake()->image('stale.jpg', 320, 240),
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('pm_execution_media', 0);

        $this->actingAs($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id,
                'part_id' => $this->part->id,
                'media_file' => UploadedFile::fake()->image('valid.jpg', 320, 240),
            ])
            ->assertOk();

        $media = PmExecutionMedia::query()->sole();
        $this->assertSame((int) $execution->id, (int) $media->pm_execution_id);
    }

    public function test_v2_media_delete_requires_execution_id_and_rejects_foreign_media(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $this->uploadV2Media($execution);
        $media = PmExecutionMedia::query()->sole();
        $deleteUrl = "/pm/executor/{$this->machine->machine_code}/media/{$media->id}";

        $this->actingAs($this->operator)
            ->deleteJson($deleteUrl)
            ->assertStatus(422)
            ->assertJsonPath('errors.execution_id.0', 'Identitas execution wajib dikirim untuk media PM V2.');

        $this->assertDatabaseHas('pm_execution_media', ['id' => $media->id]);

        $this->actingAs($this->operator)
            ->deleteJson($deleteUrl, ['execution_id' => $execution->id + 1])
            ->assertStatus(422);

        $this->assertDatabaseHas('pm_execution_media', ['id' => $media->id]);

        $this->actingAs($this->operator)
            ->deleteJson($deleteUrl, ['execution_id' => $execution->id])
            ->assertOk();

        $this->assertDatabaseMissing('pm_execution_media', ['id' => $media->id]);
        Storage::disk('public')->assertMissing($media->file_path);
    }

    public function test_legacy_media_contract_still_works_without_execution_id(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $execution = $this->startLegacyExecution();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";

        $this->actingAs($this->operator)
            ->postJson($uploadUrl, [
                'part_id' => $this->part->id,
                'part_note' => 'Foto legacy',
                'media_file' => UploadedFile::fake()->image('legacy.jpg', 320, 240),
            ])
            ->assertOk();

        $media = PmExecutionMedia::query()->sole();
        $this->assertSame((int) $execution->id, (int) $media->pm_execution_id);

        $this->actingAs($this->operator)
            ->deleteJson("/pm/executor/{$this->machine->machine_code}/media/{$media->id}")
            ->assertOk();

        $this->assertDatabaseMissing('pm_execution_media', ['id' => $media->id]);
    }

    public function test_show_never_exposes_v2_execution_to_legacy_blade(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $this->startV2Execution();

        $this->actingAs($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertRedirect("/machines/{$this->machine->machine_code}")
            ->assertSessionHas('flash_error', 'PM Executor V2 belum memiliki tampilan operasional.');
    }

    private function startV2Execution(): PmExecution
    {
        $this->actingAs($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start", [
                'expected_occurrence_id' => $this->scheduleDate->id,
            ])
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}");

        $execution = PmExecution::query()->firstOrFail();
        $this->assertTrue($execution->hasV2Definition());

        return $execution;
    }

    private function startLegacyExecution(): PmExecution
    {
        $this->actingAs($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start")
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}");

        $execution = PmExecution::query()->firstOrFail();
        $this->assertFalse($execution->hasV2Definition());

        return $execution;
    }

    private function uploadV2Media(PmExecution $execution): void
    {
        $this->actingAs($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'part_id' => $this->part->id,
                'media_file' => UploadedFile::fake()->image('v2-media.jpg', 320, 240),
            ])
            ->assertOk();
    }
}
