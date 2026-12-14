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
use App\Models\PmExecutionItem;
use App\Models\PmExecutionMedia;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use App\Services\PM\PmExecutionMediaService;
use App\Services\PM\PmExecutionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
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
        Storage::fake('local');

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
            'description' => 'Deskripsi snapshot Part V2',
            'is_active' => true,
        ]);

        PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'standard_name' => 'Kondisi V2 Media',
            'description' => 'Deskripsi snapshot Standard V2',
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
        Storage::shouldReceive('disk')->with(PmExecutionMediaService::PRIVATE_DISK)->andReturn($diskMock);

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $this->v2ExecutionPartId($execution),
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
        Storage::disk('local')->put('pm-execution-media/unrelated.jpg', 'existing');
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
            Storage::disk('local')->files('pm-execution-media'),
        );
    }

    public function test_outer_transaction_failure_after_store_cleans_new_file_and_rolls_back_row(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        Storage::disk('local')->put('pm-execution-media/unrelated-outer.jpg', 'existing');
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
            Storage::disk('local')->files('pm-execution-media'),
        );
    }

    public function test_gate_disabled_rejects_v2_start_but_legacy_start_still_works(): void
    {
        config(['pm.executor_v2_enabled' => false]);

        $this->from("/pm/executor/{$this->machine->machine_code}")
            ->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start", [
                'expected_occurrence_id' => $this->scheduleDate->id,
            ])
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}")
            ->assertSessionHasErrors('machine');

        $this->assertDatabaseCount('pm_executions', 0);

        // Workflow legacy tanpa expected_occurrence_id tetap boleh dimulai.
        $this->actingAsPrime($this->operator)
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

        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_part_id' => $this->v2ExecutionPartId($execution),
                'media_file' => UploadedFile::fake()->image('tanpa-execution.jpg', 320, 240),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.execution_id.0', 'Identitas execution wajib dikirim untuk media PM V2.');

        $this->assertDatabaseCount('pm_execution_media', 0);

        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id + 1,
                'execution_part_id' => $this->v2ExecutionPartId($execution),
                'media_file' => UploadedFile::fake()->image('stale.jpg', 320, 240),
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('pm_execution_media', 0);

        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id,
                'execution_part_id' => 0,
                'media_file' => UploadedFile::fake()->image('invalid-zero.jpg', 320, 240),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('execution_part_id');

        $this->assertDatabaseCount('pm_execution_media', 0);

        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id,
                'execution_part_id' => $this->v2ExecutionPartId($execution),
                'media_file' => UploadedFile::fake()->image('valid.jpg', 320, 240),
            ])
            ->assertOk()
            ->assertJsonPath('executionId', $execution->id)
            ->assertJsonPath('executionPartId', $this->v2ExecutionPartId($execution))
            ->assertJsonPath('media.fileType', 'photo');

        $media = PmExecutionMedia::query()->sole();
        $this->assertSame((int) $execution->id, (int) $media->pm_execution_id);
        $this->assertSame($this->v2ExecutionPartId($execution), (int) $media->pm_execution_part_id);
        $this->assertNull($media->pm_execution_item_id);
        $this->assertNull($media->pm_checksheet_part_id);
    }

    public function test_v2_media_delete_requires_execution_id_and_rejects_foreign_media(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $this->uploadV2Media($execution);
        $media = PmExecutionMedia::query()->sole();
        $deleteUrl = "/pm/executor/{$this->machine->machine_code}/media/{$media->id}";

        $this->actingAsPrime($this->operator)
            ->deleteJson($deleteUrl)
            ->assertStatus(422)
            ->assertJsonPath('errors.execution_id.0', 'Identitas execution wajib dikirim untuk media PM V2.');

        $this->assertDatabaseHas('pm_execution_media', ['id' => $media->id]);

        $this->actingAsPrime($this->operator)
            ->deleteJson($deleteUrl, ['execution_id' => $execution->id + 1])
            ->assertStatus(422);

        $this->assertDatabaseHas('pm_execution_media', ['id' => $media->id]);

        $this->actingAsPrime($this->operator)
            ->deleteJson($deleteUrl, ['execution_id' => $execution->id])
            ->assertOk();

        $this->assertDatabaseMissing('pm_execution_media', ['id' => $media->id]);
        Storage::disk('local')->assertMissing($media->file_path);
    }

    public function test_legacy_media_contract_still_works_without_execution_id(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $execution = $this->startLegacyExecution();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";

        $legacyName = str_repeat('legacy-media-', 15).'.jpg';
        $response = $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'part_id' => $this->part->id,
                'part_note' => 'Foto legacy',
                'execution_item_id' => 999999,
                'media_file' => UploadedFile::fake()->image($legacyName, 320, 240),
            ]);
        $response->assertOk()
            ->assertJsonPath('media.file_name', mb_substr($legacyName, 0, 150))
            ->assertJsonMissingPath('executionId');

        $media = PmExecutionMedia::query()->sole();
        $this->assertSame((int) $execution->id, (int) $media->pm_execution_id);
        $this->assertNull($media->pm_execution_item_id);
        $this->assertSame(mb_substr($legacyName, 0, 150), $media->file_name);

        $this->actingAsPrime($this->operator)
            ->deleteJson("/pm/executor/{$this->machine->machine_code}/media/{$media->id}")
            ->assertOk();

        $this->assertDatabaseMissing('pm_execution_media', ['id' => $media->id]);
    }

    public function test_v2_rejects_items_from_another_execution_or_machine(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        // Intent test ini jalur media item kontrak previous pada execution lama.
        $execution->forceFill(['notes_contract' => null])->save();
        $sameMachineForeignItem = $this->createForeignV2Item($this->machine, 2);
        $otherMachine = Machine::query()->create([
            'location_id' => $this->machine->location_id,
            'machine_code' => 'V2-MEDIA-OTHER',
            'machine_name' => 'Mesin V2 Media Lain',
            'qr_token' => 'qr-v2-media-other',
            'is_active' => true,
            'lifecycle_status' => 'active',
        ]);
        $otherMachineItem = $this->createForeignV2Item($otherMachine, 3);

        foreach ([$sameMachineForeignItem, $otherMachineItem] as $foreignItem) {
            $this->actingAsPrime($this->operator)
                ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                    'execution_id' => $execution->id,
                    'execution_item_id' => $foreignItem->id,
                    'media_file' => UploadedFile::fake()->image('foreign-item.jpg', 320, 240),
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.execution_item_id.0', 'Standard media tidak sesuai dengan pemeriksaan ini.');
        }

        $this->assertDatabaseCount('pm_execution_media', 0);
        $this->assertSame([], Storage::disk('local')->files('pm-execution-media'));
    }

    public function test_v2_rejects_fake_extension_files_using_detected_content(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";
        $itemId = $this->v2ItemId($execution);

        // File nyata (bukan fake bergantung MIME deklarasi) untuk membuktikan
        // deteksi konten server menolak ekstensi jpg yang dipalsukan.
        $payloads = [
            ['payload.jpg', "<?php echo 'bukan gambar'; ?>\n"],
            ['image.jpg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
        ];

        foreach ($payloads as [$name, $contents]) {
            $path = tempnam(sys_get_temp_dir(), 'pm-media-spoof-');
            $this->assertIsString($path);
            file_put_contents($path, $contents);

            try {
                $this->actingAsPrime($this->operator)
                    ->postJson($uploadUrl, [
                        'execution_id' => $execution->id,
                        'execution_part_id' => $this->v2ExecutionPartId($execution),
                        'media_file' => new UploadedFile($path, $name, null, null, true),
                    ])
                    ->assertStatus(422)
                    ->assertJsonValidationErrors('media_file');
            } finally {
                @unlink($path);
            }
        }

        $this->assertDatabaseCount('pm_execution_media', 0);
        $this->assertSame([], Storage::disk('local')->files('pm-execution-media'));
    }

    public function test_v2_mime_allowlist_rejects_svg_executable_and_gif_and_truncates_file_name(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";
        $itemId = $this->v2ItemId($execution);

        foreach ([
            UploadedFile::fake()->create('drawing.svg', 1, 'image/svg+xml'),
            UploadedFile::fake()->create('payload.jpg', 1, 'application/x-msdownload'),
            UploadedFile::fake()->create('animation.gif', 1, 'image/gif'),
        ] as $file) {
            $this->actingAsPrime($this->operator)
                ->postJson($uploadUrl, [
                    'execution_id' => $execution->id,
                    'execution_part_id' => $this->v2ExecutionPartId($execution),
                    'media_file' => $file,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('media_file');
        }

        $longName = str_repeat('standard-media-', 14).'.jpg';
        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id,
                'execution_part_id' => $this->v2ExecutionPartId($execution),
                'media_file' => UploadedFile::fake()->image($longName, 320, 240),
            ])
            ->assertOk();

        $media = PmExecutionMedia::query()->sole();
        $this->assertSame(mb_substr($longName, 0, 150), $media->file_name);
        $this->assertLessThanOrEqual(150, mb_strlen($media->file_name));
    }

    public function test_v2_photo_and_video_size_boundaries(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";
        $itemId = $this->v2ItemId($execution);

        foreach ([
            ['photo-limit.jpg', 5120, 'image/jpeg', 'photo'],
            ['video-limit.mp4', 51200, 'video/mp4', 'video'],
        ] as [$name, $kilobytes, $mimeType, $fileType]) {
            $this->actingAsPrime($this->operator)
                ->postJson($uploadUrl, [
                    'execution_id' => $execution->id,
                    'execution_part_id' => $this->v2ExecutionPartId($execution),
                    'media_file' => UploadedFile::fake()->create($name, $kilobytes, $mimeType),
                ])
                ->assertOk()
                ->assertJsonPath('media.fileType', $fileType);
        }

        // Foto di atas 5 MB ditolak service dengan kunci media_files;
        // video di atas 50 MB ditolak form request dengan kunci media_file.
        foreach ([
            ['photo-over.jpg', 5121, 'image/jpeg', 'media_files'],
            ['video-over.mp4', 51201, 'video/mp4', 'media_file'],
        ] as [$name, $kilobytes, $mimeType, $errorKey]) {
            $this->actingAsPrime($this->operator)
                ->postJson($uploadUrl, [
                    'execution_id' => $execution->id,
                    'execution_part_id' => $this->v2ExecutionPartId($execution),
                    'media_file' => UploadedFile::fake()->create($name, $kilobytes, $mimeType),
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors($errorKey);
        }

        $this->assertDatabaseCount('pm_execution_media', 2);
    }

    public function test_v2_upload_and_delete_remain_available_when_gate_disabled_but_not_after_submit(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $itemId = $this->v2ItemId($execution);
        $this->uploadV2Media($execution);
        $media = PmExecutionMedia::query()->sole();
        $uploadUrl = "/pm/executor/{$this->machine->machine_code}/media/upload";
        $deleteUrl = "/pm/executor/{$this->machine->machine_code}/media/{$media->id}";

        config(['pm.executor_v2_enabled' => false]);
        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id,
                'execution_part_id' => $this->v2ExecutionPartId($execution),
                'media_file' => UploadedFile::fake()->image('gate-disabled.jpg', 320, 240),
            ])->assertOk();
        $this->actingAsPrime($this->operator)
            ->deleteJson($deleteUrl, ['execution_id' => $execution->id])
            ->assertOk();
        $media = PmExecutionMedia::query()->sole();
        $deleteUrl = "/pm/executor/{$this->machine->machine_code}/media/{$media->id}";

        config(['pm.executor_v2_enabled' => true]);
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/submit", [
                'execution_id' => $execution->id,
                'expected_revision' => (int) $execution->revision,
                'execution_action' => [$itemId => 'OK'],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAsPrime($this->operator)
            ->postJson($uploadUrl, [
                'execution_id' => $execution->id,
                'execution_part_id' => $this->v2ExecutionPartId($execution),
                'media_file' => UploadedFile::fake()->image('after-submit.jpg', 320, 240),
            ])
            ->assertStatus(422);
        $this->actingAsPrime($this->operator)
            ->deleteJson($deleteUrl, ['execution_id' => $execution->id])
            ->assertStatus(422);

        $this->assertDatabaseHas('pm_execution_media', ['id' => $media->id]);
        Storage::disk('local')->assertExists($media->file_path);
        Storage::disk('public')->assertMissing($media->file_path);
    }

    public function test_show_groups_item_historical_and_unassigned_media(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();
        $this->uploadV2Media($execution);
        $partMedia = PmExecutionMedia::query()->sole();

        $historicalPath = 'pm-execution-media/historical.jpg';
        Storage::disk('public')->put($historicalPath, 'historical');
        $historicalMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'pm_execution_part_id' => $partMedia->pm_execution_part_id,
            'part_name_snapshot' => $this->part->part_name,
            'file_type' => 'photo',
            'file_path' => $historicalPath,
            'original_file_path' => $historicalPath,
            'file_name' => 'historical.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
        ]);

        $unassignedPath = 'pm-execution-media/unassigned.jpg';
        Storage::disk('public')->put($unassignedPath, 'unassigned');
        $unassignedMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'part_name_snapshot' => 'Part tidak diketahui',
            'file_type' => 'photo',
            'file_path' => $unassignedPath,
            'original_file_path' => $unassignedPath,
            'file_name' => 'unassigned.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
        ]);

        // Kontrak part_v1: media Part canonical dan media historis berpart beku
        // tampil pada historicalMedia yang sama; tidak ada media per-item.
        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('parts.0.standards.0.media', 0)
                ->has('parts.0.historicalMedia', 2)
                ->where('parts.0.historicalMedia.0.id', $historicalMedia->id)
                ->where('parts.0.historicalMedia.1.id', $partMedia->id)
                ->has('unassignedMedia', 1)
                ->where('unassignedMedia.0.id', $unassignedMedia->id)
                ->where('unassignedMedia.0.partNameSnapshot', 'Part tidak diketahui')
                ->missing('parts.0.media'));
    }

    public function test_show_groups_previous_contract_item_historical_and_unassigned_media(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->createPreviousContractExecution();
        $item = $execution->items()->orderBy('id')->firstOrFail();

        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_item_id' => $item->id,
                'media_file' => UploadedFile::fake()->image('previous-item.jpg', 320, 240),
            ])
            ->assertOk()
            ->assertJsonPath('executionItemId', $item->id);
        $itemMedia = PmExecutionMedia::query()->sole();

        $historicalPath = 'pm-execution-media/previous-historical.jpg';
        Storage::disk('public')->put($historicalPath, 'historical');
        $historicalMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'pm_checksheet_part_id' => $this->part->id,
            'part_name_snapshot' => $this->part->part_name,
            'file_type' => 'photo',
            'file_path' => $historicalPath,
            'original_file_path' => $historicalPath,
            'file_name' => 'previous-historical.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
        ]);

        $unassignedPath = 'pm-execution-media/previous-unassigned.jpg';
        Storage::disk('public')->put($unassignedPath, 'unassigned');
        $unassignedMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'part_name_snapshot' => 'Part tidak diketahui',
            'file_type' => 'photo',
            'file_path' => $unassignedPath,
            'original_file_path' => $unassignedPath,
            'file_name' => 'unassigned.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
        ]);

        // Kontrak previous sejati: item tanpa pm_execution_part_id, media item
        // tampil di standards.0.media, historis master-Part di historicalMedia.
        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('parts.0.standards.0.media', 1)
                ->where('parts.0.standards.0.media.0.id', $itemMedia->id)
                ->has('parts.0.historicalMedia', 1)
                ->where('parts.0.historicalMedia.0.id', $historicalMedia->id)
                ->has('unassignedMedia', 1)
                ->where('unassignedMedia.0.id', $unassignedMedia->id)
                ->where('unassignedMedia.0.partNameSnapshot', 'Part tidak diketahui')
                ->missing('parts.0.media'));
    }

    public function test_show_renders_inertia_execution_for_frozen_v2_definition(): void
    {
        config(['pm.executor_v2_enabled' => true]);
        $execution = $this->startV2Execution();

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PM/Executor/Show')
                ->where('mode', 'execution')
                ->where('execution.id', $execution->id)
                ->where('execution.revision', $execution->revision)
                ->where('parts.0.description', 'Deskripsi snapshot Part V2')
                ->where('parts.0.standards.0.description', 'Deskripsi snapshot Standard V2')
                ->has('parts', 1)
                ->has('parts.0.standards', 1));
    }

    public function test_show_keeps_legacy_blade_when_gate_disabled_for_legacy_execution(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $this->startLegacyExecution();

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertViewIs('pages.pm.executor');
    }

    public function test_show_does_not_create_execution_for_preview_when_gate_enabled(): void
    {
        config(['pm.executor_v2_enabled' => true, 'pm.review_v2_enabled' => true]);
        $this->configureContextualStandard();

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PM/Executor/Show')
                ->where('mode', 'preview')
                ->where('execution', null)
                ->where('expectedOccurrenceId', $this->scheduleDate->id)
                ->has('parts', 1));

        $this->assertDatabaseCount('pm_executions', 0);
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start", [
                'expected_occurrence_id' => $this->scheduleDate->id,
            ])
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}");

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('mode', 'execution')
                ->where('parts.0.description', 'Deskripsi snapshot Part V2')
                ->where('parts.0.standards.0.description', 'Deskripsi snapshot Standard V2'));
    }

    public function test_show_keeps_legacy_blade_for_contextual_preview_when_gate_disabled(): void
    {
        config(['pm.executor_v2_enabled' => false]);
        $this->configureContextualStandard();

        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertRedirect("/machines/{$this->machine->machine_code}")
            ->assertSessionHas('flash_error', 'Standard Condition contextual belum dapat dijalankan oleh PM Executor versi ini.');
    }

    private function configureContextualStandard(): void
    {
        $conditionOk = PmAction::query()->create([
            'action_label' => 'SEHAT',
            'category' => PmAction::CATEGORY_CONDITION,
            'semantic_code' => null,
            'is_active' => true,
        ]);
        $conditionNg = PmAction::query()->create([
            'action_label' => 'TIDAK SEHAT',
            'category' => PmAction::CATEGORY_CONDITION,
            'semantic_code' => null,
            'is_active' => true,
        ]);
        $maintenance = PmAction::query()->create([
            'action_label' => 'PELUMASAN',
            'category' => PmAction::CATEGORY_MAINTENANCE,
            'semantic_code' => null,
            'is_active' => true,
        ]);
        $standard = PmChecksheetStandard::query()->sole();
        $standard->forceFill(['selection_mode' => 'contextual'])->save();
        $standard->actions()->sync([
            $conditionOk->id => ['position' => 1, 'semantic_code' => 'ok'],
            $conditionNg->id => ['position' => 2, 'semantic_code' => 'ng'],
            $maintenance->id => ['position' => 3, 'semantic_code' => null],
        ]);
    }

    private function createForeignV2Item(Machine $machine, int $day): PmExecutionItem
    {
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $this->scheduleDate->pm_schedule_id,
            'machine_id' => $machine->id,
            'scheduled_date' => now()->addDays($day)->toDateString(),
            'status' => 'scheduled',
        ]);
        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
            'definition_snapshot_at' => now(),
            'checksheet_id_snapshot' => PmChecksheet::query()->value('id'),
        ]);

        return $execution->items()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'pm_checksheet_standard_id' => PmChecksheetStandard::query()->value('id'),
            'part_name_snapshot' => $this->part->part_name,
            'standard_name_snapshot' => 'Standard asing',
            'input_type_snapshot' => 'action',
            'definition_context_snapshot' => ['version' => 'v2'],
        ]);
    }

    private function createPreviousContractExecution(): PmExecution
    {
        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $this->scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
            'definition_snapshot_at' => now(),
            'checksheet_id_snapshot' => PmChecksheet::query()->value('id'),
            'checksheet_code_snapshot' => 'PM-CH-V2-MEDIA',
            'checksheet_name_snapshot' => 'Checksheet V2 Media',
            'notes_contract' => null,
        ]);

        $standard = PmChecksheetStandard::query()->sole();
        $execution->items()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'pm_checksheet_standard_id' => $standard->id,
            'pm_execution_part_id' => null,
            'part_name_snapshot' => $this->part->part_name,
            'standard_name_snapshot' => $standard->standard_name,
            'input_type_snapshot' => $standard->input_type,
            'action_options_snapshot' => ['OK', 'NG'],
            'is_required_snapshot' => true,
            'definition_context_snapshot' => ['version' => 'v2'],
        ]);

        $this->assertTrue($execution->hasV2Definition());
        $this->assertFalse($execution->usesPartDocumentation());
        $this->assertNull($execution->items()->firstOrFail()->pm_execution_part_id);

        return $execution;
    }

    private function startV2Execution(): PmExecution
    {
        $this->actingAsPrime($this->operator)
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
        $this->actingAsPrime($this->operator)
            ->post("/pm/executor/{$this->machine->machine_code}/start")
            ->assertRedirect("/pm/executor/{$this->machine->machine_code}");

        $execution = PmExecution::query()->firstOrFail();
        $this->assertFalse($execution->hasV2Definition());

        return $execution;
    }

    private function uploadV2Media(PmExecution $execution): void
    {
        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'execution_part_id' => $this->v2ExecutionPartId($execution),
                'media_file' => UploadedFile::fake()->image('v2-media.jpg', 320, 240),
            ])
            ->assertOk();
    }

    private function v2ExecutionPartId(PmExecution $execution): int
    {
        $executionPartId = $execution->parts()->orderBy('id')->value('id');

        $this->assertNotNull($executionPartId, 'Execution Part beku belum ada untuk fixture media canonical.');

        return (int) $executionPartId;
    }

    private function v2ItemId(PmExecution $execution): int
    {
        return (int) $execution->items()->value('id');
    }
}
