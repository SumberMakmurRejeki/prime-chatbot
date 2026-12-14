<?php

namespace Tests\Feature\Feature\Security;

use App\Models\Breakdown;
use App\Models\BreakdownMedia;
use App\Models\GuestSession;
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
use App\Models\ReportExport;
use App\Models\User;
use App\Services\Report\ReportExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regression TASK-19.03 Jalur B untuk hardening media privat dan export.
 *
 * File baru wajib berada di disk privat (`local`) sehingga tidak dapat
 * diakses langsung melalui URL publik; preview memakai route aplikasi
 * aktual dengan pemeriksaan mengikuti kontrak baca existing. File
 * historis di disk publik tetap terbaca melalui endpoint terautentikasi
 * yang sama tanpa dipindahkan dan tanpa membagikan URL storage publik.
 * Upload wajib ditolak berdasarkan MIME konten aktual, bukan ekstensi.
 */
class PrivateMediaExportHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected Machine $machine;

    protected PmChecksheetPart $part;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $location = Location::query()->create([
            'location_code' => 'LOC-PRIV-01',
            'location_name' => 'Area Privat',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'PRIV-001',
            'machine_name' => 'Mesin Privat',
            'qr_token' => 'qr-priv-001',
            'is_active' => true,
        ]);

        $this->admin = User::query()->create([
            'name' => 'Admin Privat',
            'username' => 'admin.privat',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator Privat',
            'username' => 'operator.privat',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'PM-CH-PRIV-001',
            'checksheet_name' => 'Checksheet Privat',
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
            'part_name' => 'Gearbox Privat',
            'is_active' => true,
        ]);

        PmChecksheetStandard::query()->create([
            'pm_checksheet_part_id' => $this->part->id,
            'standard_name' => 'Kondisi Gearbox Privat',
            'input_type' => 'action',
            'action_options' => ['OK', 'GANTI', 'REPAIR'],
            'is_required' => true,
            'is_active' => true,
        ]);
    }

    public function test_new_breakdown_temp_media_is_private_and_preview_url_points_to_authenticated_endpoint(): void
    {
        $response = $this->actingAsPrime($this->operator)->post('/breakdown/media/upload', [
            'machine_code' => $this->machine->machine_code,
            'media_file' => UploadedFile::fake()->image('kerusakan-privat.jpg', 600, 400),
        ]);

        $response->assertOk();
        $path = (string) $response->json('media.file_path');

        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        $breakdown = Breakdown::query()->create([
            'breakdown_code' => 'BRK-PRIV-TEMP-001',
            'machine_id' => $this->machine->id,
            'pm_checksheet_part_id' => $this->part->id,
            'machine_name_snapshot' => $this->machine->machine_name,
            'location_name_snapshot' => $this->machine->location?->location_name,
            'part_name_snapshot' => $this->part->part_name,
            'problem' => 'Fixture preview URL breakdown',
            'status' => 'open',
            'breakdown_at' => now(),
            'created_by' => $this->operator->id,
            'created_by_name_snapshot' => $this->operator->name,
        ]);

        $media = BreakdownMedia::query()->create([
            'breakdown_id' => $breakdown->id,
            'file_type' => 'photo',
            'file_path' => $path,
            'original_file_path' => $path,
            'file_name' => 'kerusakan-privat.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => Storage::disk('local')->size($path),
            'original_file_size' => Storage::disk('local')->size($path),
            'compressed_file_size' => Storage::disk('local')->size($path),
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $this->assertSame(route('media.breakdown.preview', $media), $media->previewUrl());
    }

    public function test_historical_breakdown_media_preview_url_uses_authenticated_endpoint_even_on_public_disk(): void
    {
        // File historis tetap berada di disk publik tanpa dipindahkan,
        // tetapi URL yang dibagikan wajib memakai endpoint terautentikasi.
        Storage::disk('public')->put('breakdown-media/lama.jpg', 'isi-lama');

        $breakdown = Breakdown::query()->create([
            'breakdown_code' => 'BRK-PRIV-LAMA-001',
            'machine_id' => $this->machine->id,
            'pm_checksheet_part_id' => $this->part->id,
            'machine_name_snapshot' => $this->machine->machine_name,
            'location_name_snapshot' => $this->machine->location?->location_name,
            'part_name_snapshot' => $this->part->part_name,
            'problem' => 'Fixture URL historis breakdown',
            'status' => 'open',
            'breakdown_at' => now(),
            'created_by' => $this->operator->id,
            'created_by_name_snapshot' => $this->operator->name,
        ]);

        $media = BreakdownMedia::query()->create([
            'breakdown_id' => $breakdown->id,
            'file_type' => 'photo',
            'file_path' => 'breakdown-media/lama.jpg',
            'original_file_path' => 'breakdown-media/lama.jpg',
            'file_name' => 'lama.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 8,
            'original_file_size' => 8,
            'compressed_file_size' => 8,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $this->assertSame(route('media.breakdown.preview', $media), $media->previewUrl());
        $this->assertStringNotContainsString('/storage/', $media->previewUrl());
    }

    public function test_breakdown_upload_rejects_spoofed_image_content(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'breakdown-spoof-');
        $this->assertIsString($path);
        file_put_contents($path, "<?php echo 'bukan gambar'; ?>\n");

        try {
            $this->actingAsPrime($this->operator)
                ->postJson('/breakdown/media/upload', [
                    'machine_code' => $this->machine->machine_code,
                    'media_file' => new UploadedFile($path, 'palsu.jpg', null, null, true),
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('media_file');
        } finally {
            @unlink($path);
        }

        $this->assertSame([], Storage::disk('local')->files('breakdown-media-temp'));
        $this->assertSame([], Storage::disk('public')->files('breakdown-media-temp'));
    }

    public function test_breakdown_upload_rejects_svg_content(): void
    {
        $this->actingAsPrime($this->operator)
            ->postJson('/breakdown/media/upload', [
                'machine_code' => $this->machine->machine_code,
                'media_file' => UploadedFile::fake()->create('gambar.svg', 1, 'image/svg+xml'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('media_file');

        $this->assertSame([], Storage::disk('local')->files('breakdown-media-temp'));
    }

    public function test_pm_upload_request_rejects_unsupported_content_before_service(): void
    {
        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'media_file' => UploadedFile::fake()->create('catatan.txt', 1, 'text/plain'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('media_file');
    }

    public function test_pm_media_preview_url_uses_authenticated_endpoint_for_new_files(): void
    {
        Storage::disk('local')->put('pm-execution-media/baru.jpg', 'isi-baru');

        $checksheetMachine = PmChecksheetMachine::query()->where('machine_id', $this->machine->id)->firstOrFail();
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'scheduled',
        ]);

        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $media = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/baru.jpg',
            'original_file_path' => 'pm-execution-media/baru.jpg',
            'file_name' => 'baru.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 8,
            'original_file_size' => 8,
            'compressed_file_size' => 8,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $this->assertSame(route('media.pm.preview', $media), $media->previewUrl());
    }

    public function test_pm_media_preview_url_uses_authenticated_endpoint_even_for_historical_files(): void
    {
        // File historis tetap berada di disk publik tanpa dipindahkan,
        // tetapi URL yang dibagikan wajib memakai endpoint terautentikasi.
        Storage::disk('public')->put('pm-execution-media/lama.jpg', 'isi-lama');

        $checksheetMachine = PmChecksheetMachine::query()->where('machine_id', $this->machine->id)->firstOrFail();
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->subDay()->toDateString(),
            'status' => 'scheduled',
        ]);

        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $media = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/lama.jpg',
            'original_file_path' => 'pm-execution-media/lama.jpg',
            'file_name' => 'lama.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 8,
            'original_file_size' => 8,
            'compressed_file_size' => 8,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $this->assertSame(route('media.pm.preview', $media), $media->previewUrl());
        $this->assertStringNotContainsString('/storage/', $media->previewUrl());
    }

    public function test_export_download_path_resolves_private_then_historical_public(): void
    {
        Storage::disk('local')->put('exports/report-privat.pdf', 'pdf-privat');
        Storage::disk('public')->put('exports/report-lama.pdf', 'pdf-lama');

        $service = app(ReportExportService::class);

        $privateExport = new ReportExport([
            'status' => 'completed',
            'file_path' => 'exports/report-privat.pdf',
        ]);
        $historicalExport = new ReportExport([
            'status' => 'completed',
            'file_path' => 'exports/report-lama.pdf',
        ]);

        $this->assertSame(
            Storage::disk('local')->path('exports/report-privat.pdf'),
            $service->downloadPath($privateExport),
        );
        $this->assertSame(
            Storage::disk('public')->path('exports/report-lama.pdf'),
            $service->downloadPath($historicalExport),
        );
    }

    public function test_export_download_endpoints_require_admin_and_serve_private_artifact(): void
    {
        Storage::disk('local')->put('exports/report-admin.pdf', 'pdf-isi-admin');

        $export = ReportExport::query()->create([
            'report_type' => 'pm',
            'file_type' => 'pdf',
            'status' => 'completed',
            'file_name' => 'report-admin.pdf',
            'file_path' => 'exports/report-admin.pdf',
            'requested_by' => $this->admin->id,
            'requested_by_name_snapshot' => $this->admin->name,
            'requested_at' => now(),
            'completed_at' => now(),
        ]);

        // Operator tidak boleh mengunduh export Admin.
        $this->actingAsPrime($this->operator)
            ->get('/report/exports/'.$export->id.'/download')
            ->assertRedirect('/403');

        $this->actingAsPrime($this->operator)
            ->get('/report/breakdown/exports/'.$export->id.'/download')
            ->assertRedirect('/403');

        // Tamu tidak boleh mengunduh export Admin.
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Guest Privat',
            'session_id' => 'guest-session-privat',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get('/report/exports/'.$export->id.'/download')
            ->assertRedirect('/403');

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get('/report/breakdown/exports/'.$export->id.'/download')
            ->assertRedirect('/403');

        // Admin yang berhak tetap memperoleh artefak PM privat melalui
        // endpoint PM-nya; endpoint breakdown menolak artefak PM.
        // BinaryFileResponse tidak boleh mengubah respons download
        // menjadi public karena artefak export bersifat privat.
        $pmDownloadResponse = $this->actingAsPrime($this->admin)
            ->get('/report/exports/'.$export->id.'/download')
            ->assertOk()
            ->assertDownload('report-admin.pdf');
        $this->assertStringContainsString('private', (string) $pmDownloadResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $pmDownloadResponse->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $pmDownloadResponse->headers->get('Cache-Control'));

        $this->actingAsPrime($this->admin)
            ->get('/report/breakdown/exports/'.$export->id.'/download')
            ->assertNotFound();

        Storage::disk('local')->put('exports/report-breakdown-admin.pdf', 'pdf-isi-breakdown');

        $breakdownExport = ReportExport::query()->create([
            'report_type' => 'breakdown',
            'file_type' => 'pdf',
            'status' => 'completed',
            'file_name' => 'report-breakdown-admin.pdf',
            'file_path' => 'exports/report-breakdown-admin.pdf',
            'requested_by' => $this->admin->id,
            'requested_by_name_snapshot' => $this->admin->name,
            'requested_at' => now(),
            'completed_at' => now(),
        ]);

        $breakdownDownloadResponse = $this->actingAsPrime($this->admin)
            ->get('/report/breakdown/exports/'.$breakdownExport->id.'/download')
            ->assertOk()
            ->assertDownload('report-breakdown-admin.pdf');
        $this->assertStringContainsString('private', (string) $breakdownDownloadResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $breakdownDownloadResponse->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $breakdownDownloadResponse->headers->get('Cache-Control'));

        $this->actingAsPrime($this->admin)
            ->get('/report/exports/'.$breakdownExport->id.'/download')
            ->assertNotFound();
    }

    public function test_breakdown_store_with_media_persists_file_on_private_disk(): void
    {
        $this->actingAsPrime($this->operator)->post("/breakdown/input/{$this->machine->machine_code}", [
            'part_selection' => (string) $this->part->id,
            'problem' => 'Vibrasi privat tinggi',
            'breakdown_at' => now()->format('Y-m-d H:i:s'),
            'media' => [
                UploadedFile::fake()->image('vibrasi-privat.jpg', 500, 500),
            ],
        ])->assertRedirect("/machines/{$this->machine->machine_code}");

        $media = BreakdownMedia::query()->firstOrFail();

        Storage::disk('local')->assertExists($media->file_path);
        Storage::disk('public')->assertMissing($media->file_path);
    }

    public function test_pm_preview_endpoint_binds_operator_to_execution_owner(): void
    {
        $otherOperator = User::query()->create([
            'name' => 'Operator Lain Privat',
            'username' => 'operator.lain.privat',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->where('machine_id', $this->machine->id)->firstOrFail();
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'in_progress',
        ]);

        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        Storage::disk('local')->put('pm-execution-media/endpoint.jpg', 'isi-endpoint');

        $media = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/endpoint.jpg',
            'original_file_path' => 'pm-execution-media/endpoint.jpg',
            'file_name' => 'endpoint.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 12,
            'original_file_size' => 12,
            'compressed_file_size' => 12,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $otherMachine = Machine::query()->create([
            'location_id' => $this->machine->location_id,
            'machine_code' => 'PRIV-002',
            'machine_name' => 'Mesin Privat Lain',
            'qr_token' => 'qr-priv-002',
            'is_active' => true,
        ]);
        $otherChecksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'PM-CH-PRIV-002',
            'checksheet_name' => 'Checksheet Privat Lain',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $otherChecksheetMachine = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $otherChecksheet->id,
            'machine_id' => $otherMachine->id,
            'created_by' => $this->admin->id,
        ]);
        $otherSchedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $otherChecksheetMachine->id,
            'operational_from' => now()->subDays(2)->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDays(2)->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        // Occurrence mesin lain sudah selesai sehingga tidak menjadi
        // canonical execution yang dapat diresolusi executor saat ini.
        $otherScheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $otherSchedule->id,
            'machine_id' => $otherMachine->id,
            'scheduled_date' => now()->subDay()->toDateString(),
            'status' => 'approved',
        ]);
        $otherExecution = PmExecution::query()->create([
            'pm_schedule_date_id' => $otherScheduleDate->id,
            'machine_id' => $otherMachine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'approved',
            'started_at' => now()->subDay(),
            'submitted_at' => now()->subDay(),
            'approved_at' => now()->subDay(),
            'approved_by' => $this->admin->id,
            'approved_by_name_snapshot' => $this->admin->name,
        ]);
        Storage::disk('local')->put('pm-execution-media/mesin-lain.jpg', 'isi-mesin-lain');
        $otherMachineMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $otherExecution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/mesin-lain.jpg',
            'original_file_path' => 'pm-execution-media/mesin-lain.jpg',
            'file_name' => 'mesin-lain.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 15,
            'original_file_size' => 15,
            'compressed_file_size' => 15,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $url = '/media/pm/'.$media->id.'/preview';
        $otherMachineUrl = '/media/pm/'.$otherMachineMedia->id.'/preview';

        // Tamu (sesi guest PRIME) tidak boleh mempreview media privat.
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Guest Preview',
            'session_id' => 'guest-session-preview',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get($url)->assertRedirect(route('forbidden'));

        // Tanpa sesi apa pun diarahkan ke login oleh prime.auth.
        $this->flushSession();
        $this->get($url)->assertRedirect(route('login'));

        // Operator lain ditolak selama execution pemilik tercatat; hak
        // baca mengikuti kepemilikan, bukan occurrence executor aktif.
        $this->actingAsPrime($otherOperator)->get($url)->assertStatus(403);
        $this->actingAsPrime($otherOperator)->get($otherMachineUrl)->assertStatus(403);

        // Operator pemilik tetap membaca media miliknya pada execution
        // mesin lain karena izin baca terikat operator_id executionnya.
        $this->actingAsPrime($this->operator)->get($otherMachineUrl)->assertOk()->assertHeader('Content-Length', (string) strlen('isi-mesin-lain'));

        // Operator pemilik canonical execution dan Admin memperoleh file.
        $response = $this->actingAsPrime($this->operator)->get($url)->assertOk()->assertHeader('Content-Length', (string) strlen('isi-endpoint'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->actingAsPrime($this->admin)->get($url)->assertOk()->assertHeader('Content-Length', (string) strlen('isi-endpoint'));
        $this->actingAsPrime($this->admin)->get($otherMachineUrl)->assertOk()->assertHeader('Content-Length', (string) strlen('isi-mesin-lain'));

        // BinaryFileResponse mempertahankan dukungan Range untuk seeking video.
        Storage::disk('local')->put('pm-execution-media/range.mp4', '0123456789abcdef');
        $rangeMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'video',
            'file_path' => 'pm-execution-media/range.mp4',
            'original_file_path' => 'pm-execution-media/range.mp4',
            'file_name' => 'range.mp4',
            'mime_type' => 'video/mp4',
            'file_size' => 16,
            'original_file_size' => 16,
            'compressed_file_size' => 16,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $this->actingAsPrime($this->operator)
            ->withHeader('Range', 'bytes=2-5')
            ->get('/media/pm/'.$rangeMedia->id.'/preview')
            ->assertStatus(206)
            ->assertHeader('Content-Length', '4')
            ->assertHeader('Content-Range', 'bytes 2-5/16');
    }

    public function test_breakdown_preview_endpoint_is_admin_only_like_existing_reader(): void
    {
        $otherOperator = User::query()->create([
            'name' => 'Operator Lain Breakdown',
            'username' => 'operator.lain.breakdown',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $breakdown = Breakdown::query()->create([
            'breakdown_code' => 'BRK-PRIV-001',
            'machine_id' => $this->machine->id,
            'pm_checksheet_part_id' => $this->part->id,
            'machine_name_snapshot' => $this->machine->machine_name,
            'location_name_snapshot' => $this->machine->location?->location_name,
            'part_name_snapshot' => $this->part->part_name,
            'problem' => 'Masalah privat endpoint',
            'status' => 'open',
            'breakdown_at' => now(),
            'created_by' => $this->operator->id,
            'created_by_name_snapshot' => $this->operator->name,
        ]);

        Storage::disk('local')->put('breakdown-media/endpoint.jpg', 'isi-breakdown-endpoint');

        $media = BreakdownMedia::query()->create([
            'breakdown_id' => $breakdown->id,
            'file_type' => 'photo',
            'file_path' => 'breakdown-media/endpoint.jpg',
            'original_file_path' => 'breakdown-media/endpoint.jpg',
            'file_name' => 'endpoint-breakdown.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 22,
            'original_file_size' => 22,
            'compressed_file_size' => 22,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $url = '/media/breakdown/'.$media->id.'/preview';

        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Guest Breakdown Preview',
            'session_id' => 'guest-session-breakdown-preview',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get($url)->assertRedirect(route('forbidden'));

        $this->flushSession();
        $this->get($url)->assertRedirect(route('login'));

        // Satu-satunya reader preview persisten existing adalah Breakdown
        // Review admin-only; pembuat breakdown Operator tidak berhak.
        $this->actingAsPrime($otherOperator)->get($url)->assertStatus(403);
        $this->actingAsPrime($this->operator)->get($url)->assertStatus(403);

        $this->actingAsPrime($this->admin)->get($url)->assertOk()->assertHeader('Content-Length', (string) strlen('isi-breakdown-endpoint'));
    }

    public function test_historical_pm_media_on_public_disk_is_served_through_authenticated_preview(): void
    {
        $checksheetMachine = PmChecksheetMachine::query()->where('machine_id', $this->machine->id)->firstOrFail();
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'in_progress',
        ]);

        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        // File historis tetap di disk publik dan tidak ada salinan di
        // disk privat; endpoint terautentikasi yang menyajikannya
        // setelah pemeriksaan izin pemilik atau Admin.
        Storage::disk('public')->put('pm-execution-media/endpoint-lama.jpg', 'isi-endpoint-lama');
        Storage::disk('local')->assertMissing('pm-execution-media/endpoint-lama.jpg');

        $media = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/endpoint-lama.jpg',
            'original_file_path' => 'pm-execution-media/endpoint-lama.jpg',
            'file_name' => 'endpoint-lama.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 18,
            'original_file_size' => 18,
            'compressed_file_size' => 18,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $this->assertSame(route('media.pm.preview', $media), $media->previewUrl());

        $url = '/media/pm/'.$media->id.'/preview';

        // Pemeriksaan tanpa sesi dan sesi guest dilakukan sebelum
        // actingAsPrime agar tidak ada user terautentikasi yang tersisa.
        $this->get($url)->assertRedirect(route('login'));

        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Guest Historis PM',
            'session_id' => 'guest-session-historis-pm',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get($url)->assertRedirect(route('forbidden'));

        $response = $this->actingAsPrime($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-endpoint-lama'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));

        // Pemilik historis tetap membaca filenya melalui endpoint yang
        // sama; operator lain ditolak selama owner execution tercatat.
        $this->actingAsPrime($this->operator)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-endpoint-lama'));
        $otherOperator = User::query()->create([
            'name' => 'Operator Lain Historis PM',
            'username' => 'operator.lain.historis.pm',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
        $this->actingAsPrime($otherOperator)->get($url)->assertStatus(403);
    }

    public function test_historical_breakdown_media_on_public_disk_is_served_to_admin_only(): void
    {
        $breakdown = Breakdown::query()->create([
            'breakdown_code' => 'BRK-PRIV-LAMA-002',
            'machine_id' => $this->machine->id,
            'pm_checksheet_part_id' => $this->part->id,
            'machine_name_snapshot' => $this->machine->machine_name,
            'location_name_snapshot' => $this->machine->location?->location_name,
            'part_name_snapshot' => $this->part->part_name,
            'problem' => 'Masalah historis endpoint',
            'status' => 'open',
            'breakdown_at' => now(),
            'created_by' => $this->operator->id,
            'created_by_name_snapshot' => $this->operator->name,
        ]);

        // File historis tetap di disk publik; hanya Admin yang berhak
        // membacanya melalui endpoint terautentikasi.
        Storage::disk('public')->put('breakdown-media/endpoint-lama.jpg', 'isi-breakdown-lama');

        $media = BreakdownMedia::query()->create([
            'breakdown_id' => $breakdown->id,
            'file_type' => 'photo',
            'file_path' => 'breakdown-media/endpoint-lama.jpg',
            'original_file_path' => 'breakdown-media/endpoint-lama.jpg',
            'file_name' => 'endpoint-lama.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 20,
            'original_file_size' => 20,
            'compressed_file_size' => 20,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $url = '/media/breakdown/'.$media->id.'/preview';

        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Guest Historis Breakdown',
            'session_id' => 'guest-session-historis-breakdown',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get($url)->assertRedirect(route('forbidden'));

        $this->flushSession();
        $this->get($url)->assertRedirect(route('login'));

        $this->actingAsPrime($this->operator)->get($url)->assertStatus(403);

        $response = $this->actingAsPrime($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-breakdown-lama'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_owner_operator_can_preview_own_media_after_waiting_review_without_regaining_edit_access(): void
    {
        $otherOperator = User::query()->create([
            'name' => 'Operator Lain Waiting',
            'username' => 'operator.lain.waiting',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->where('machine_id', $this->machine->id)->firstOrFail();
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        // Submit menandai occurrence dan execution sebagai waiting_review;
        // hak baca media pemilik tidak boleh ikut hilang pada titik ini.
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'waiting_review',
            'status_changed_at' => now(),
        ]);

        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'waiting_review',
            'started_at' => now()->subHour(),
            'submitted_at' => now(),
        ]);

        Storage::disk('local')->put('pm-execution-media/submitted.jpg', 'isi-submitted');

        $media = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/submitted.jpg',
            'original_file_path' => 'pm-execution-media/submitted.jpg',
            'file_name' => 'submitted.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 13,
            'original_file_size' => 13,
            'compressed_file_size' => 13,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        Storage::disk('local')->put('pm-execution-media/submitted-range.mp4', '0123456789abcdef');
        $rangeMedia = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'video',
            'file_path' => 'pm-execution-media/submitted-range.mp4',
            'original_file_path' => 'pm-execution-media/submitted-range.mp4',
            'file_name' => 'submitted-range.mp4',
            'mime_type' => 'video/mp4',
            'file_size' => 16,
            'original_file_size' => 16,
            'compressed_file_size' => 16,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $url = '/media/pm/'.$media->id.'/preview';
        $rangeUrl = '/media/pm/'.$rangeMedia->id.'/preview';

        // Pemilik tetap membaca medianya setelah Submit; Admin melalui
        // PM Review juga tetap memperoleh file yang sama.
        $response = $this->actingAsPrime($this->operator)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-submitted'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));

        $this->actingAsPrime($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-submitted'));

        // Operator lain ditolak selama owner execution tercatat, termasuk
        // ketika meminta sebagian isi video melalui header Range.
        $this->actingAsPrime($otherOperator)->get($url)->assertStatus(403);
        $this->actingAsPrime($otherOperator)
            ->withHeader('Range', 'bytes=2-5')
            ->get($rangeUrl)
            ->assertStatus(403);

        // Seeking video pemilik tetap bekerja pada respons privat.
        $rangeResponse = $this->actingAsPrime($this->operator)
            ->withHeader('Range', 'bytes=2-5')
            ->get($rangeUrl)
            ->assertStatus(206)
            ->assertHeader('Content-Length', '4')
            ->assertHeader('Content-Range', 'bytes 2-5/16');
        $this->assertStringContainsString('private', (string) $rangeResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $rangeResponse->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $rangeResponse->headers->get('Cache-Control'));

        // Hak baca tidak membuka kembali editing: Executor menolak
        // occurrence waiting_review dan mengembalikan operator ke mesin.
        $this->actingAsPrime($this->operator)
            ->get("/pm/executor/{$this->machine->machine_code}")
            ->assertRedirect(route('machines.show', $this->machine));

        // Upload dan delete tetap mengikuti lifecycle in_progress.
        $this->actingAsPrime($this->operator)
            ->postJson("/pm/executor/{$this->machine->machine_code}/media/upload", [
                'execution_id' => $execution->id,
                'media_file' => UploadedFile::fake()->image('sesudah-submit.jpg', 320, 240),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('media')
            ->assertJsonPath('errors.media.0', 'Media PM hanya dapat diunggah saat PM sedang dikerjakan.');
        $this->assertSame(2, PmExecutionMedia::query()->count());

        $this->actingAsPrime($this->operator)
            ->deleteJson("/pm/executor/{$this->machine->machine_code}/media/{$media->id}", [
                'execution_id' => $execution->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('media')
            ->assertJsonPath('errors.media.0', 'Media PM hanya dapat dihapus saat PM sedang dikerjakan.');
        $this->assertDatabaseHas('pm_execution_media', ['id' => $media->id]);
    }

    public function test_historical_pm_media_without_owner_uses_canonical_fallback_and_fails_closed_after_submit(): void
    {
        $otherOperator = User::query()->create([
            'name' => 'Operator Lain Historis',
            'username' => 'operator.lain.historis',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->where('machine_id', $this->machine->id)->firstOrFail();
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'in_progress',
        ]);

        // Data historis tanpa owner yang tercatat tetap memakai resolver
        // kanonis existing; null tidak boleh berarti semua operator bebas.
        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => null,
            'operator_name_snapshot' => null,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        Storage::disk('local')->put('pm-execution-media/historis-tanpa-pemilik.jpg', 'isi-historis-tanpa-pemilik');

        $media = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/historis-tanpa-pemilik.jpg',
            'original_file_path' => 'pm-execution-media/historis-tanpa-pemilik.jpg',
            'file_name' => 'historis-tanpa-pemilik.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 26,
            'original_file_size' => 26,
            'compressed_file_size' => 26,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $url = '/media/pm/'.$media->id.'/preview';

        // Selagi occurrence masih canonical in_progress, fallback existing
        // tetap berlaku untuk Operator; Admin selalu berhak.
        $this->actingAsPrime($this->operator)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-historis-tanpa-pemilik'));
        $this->actingAsPrime($otherOperator)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-historis-tanpa-pemilik'));
        $this->actingAsPrime($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-historis-tanpa-pemilik'));

        // Setelah Submit, resolver kanonis tidak lagi menyelesaikan
        // occurrence ini sehingga fallback gagal secara tertutup.
        $execution->forceFill(['status' => 'waiting_review', 'submitted_at' => now()])->save();
        $scheduleDate->forceFill(['status' => 'waiting_review', 'status_changed_at' => now()])->save();

        $this->actingAsPrime($this->operator)->get($url)->assertStatus(403);
        $this->actingAsPrime($otherOperator)->get($url)->assertStatus(403);
        $this->actingAsPrime($this->admin)->get($url)
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('isi-historis-tanpa-pemilik'));
    }

    public function test_soft_deleted_pm_execution_media_is_not_served_through_preview_endpoint(): void
    {
        $checksheetMachine = PmChecksheetMachine::query()->where('machine_id', $this->machine->id)->firstOrFail();
        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'operational_from' => now()->subDay()->toDateString(),
            'frequency_type' => 'daily',
            'start_date' => now()->subDay()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'lifecycle_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $this->machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'in_progress',
        ]);

        $execution = PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $this->machine->id,
            'operator_id' => $this->operator->id,
            'operator_name_snapshot' => $this->operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        Storage::disk('local')->put('pm-execution-media/terhapus.jpg', 'isi-terhapus');

        $media = PmExecutionMedia::query()->create([
            'pm_execution_id' => $execution->id,
            'file_type' => 'photo',
            'file_path' => 'pm-execution-media/terhapus.jpg',
            'original_file_path' => 'pm-execution-media/terhapus.jpg',
            'file_name' => 'terhapus.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 12,
            'original_file_size' => 12,
            'compressed_file_size' => 12,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        // Execution soft-deleted bukan resource preview aktif; endpoint
        // menolaknya sebelum file apa pun disajikan.
        $execution->delete();

        $url = '/media/pm/'.$media->id.'/preview';

        $this->actingAsPrime($this->operator)->get($url)->assertStatus(403);
        $this->actingAsPrime($this->admin)->get($url)->assertStatus(403);
    }

    public function test_soft_deleted_breakdown_media_is_not_served_through_preview_endpoint(): void
    {
        $breakdown = Breakdown::query()->create([
            'breakdown_code' => 'BRK-PRIV-HAPUS-003',
            'machine_id' => $this->machine->id,
            'pm_checksheet_part_id' => $this->part->id,
            'machine_name_snapshot' => $this->machine->machine_name,
            'location_name_snapshot' => $this->machine->location?->location_name,
            'part_name_snapshot' => $this->part->part_name,
            'problem' => 'Masalah parent terhapus',
            'status' => 'open',
            'breakdown_at' => now(),
            'created_by' => $this->operator->id,
            'created_by_name_snapshot' => $this->operator->name,
        ]);

        Storage::disk('local')->put('breakdown-media/parent-terhapus.jpg', 'isi-parent-terhapus');

        $media = BreakdownMedia::query()->create([
            'breakdown_id' => $breakdown->id,
            'file_type' => 'photo',
            'file_path' => 'breakdown-media/parent-terhapus.jpg',
            'original_file_path' => 'breakdown-media/parent-terhapus.jpg',
            'file_name' => 'parent-terhapus.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 19,
            'original_file_size' => 19,
            'compressed_file_size' => 19,
            'uploaded_by' => $this->operator->id,
            'uploaded_by_name_snapshot' => $this->operator->name,
        ]);

        $url = '/media/breakdown/'.$media->id.'/preview';

        // Parent aktif tetap dapat dibaca Admin melalui kontrak existing.
        $this->actingAsPrime($this->admin)->get($url)->assertOk();

        // Breakdown soft-deleted bukan resource preview aktif; endpoint
        // menolaknya meskipun pemanggil adalah Admin, sama seperti PM.
        $breakdown->delete();

        $this->actingAsPrime($this->admin)->get($url)->assertStatus(403);
        $this->actingAsPrime($this->operator)->get($url)->assertStatus(403);
    }
}
