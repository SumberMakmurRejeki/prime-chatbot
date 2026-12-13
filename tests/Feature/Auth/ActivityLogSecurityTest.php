<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\EnsurePrimeRole;
use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\Auth\ActivityLogService;
use App\Services\Master\MachineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ActivityLogSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    private Machine $machine;

    private const SYNTHETIC_QR_TOKEN = 'qr-synthetic-secret-001';

    private const SYNTHETIC_INVALID_QR_TOKEN = 'qr-synthetic-invalid-001';

    private const SYNTHETIC_PASSWORD = 'Synthetic-Password-001!';

    private const SYNTHETIC_PASSWORD_HASH = '$2y$10$syntheticpasswordhashvalue0000000000000000';

    private const SYNTHETIC_API_KEY = 'sk-synthetic-api-key-001';

    private const SYNTHETIC_COOKIE = 'remember_web_synthetic_cookie';

    protected function setUp(): void
    {
        parent::setUp();

        $location = Location::query()->create([
            'location_code' => 'LOC-ACT',
            'location_name' => 'Line Activity',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-ACT-001',
            'machine_name' => 'Activity Machine',
            'qr_token' => self::SYNTHETIC_QR_TOKEN,
            'is_active' => true,
        ]);

        $this->admin = User::query()->create([
            'name' => 'Admin Activity',
            'username' => 'admin.activity',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator Activity',
            'username' => 'operator.activity',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
    }

    public function test_qr_valid_before_login_keeps_workflow_without_raw_token_in_log(): void
    {
        // Skenario A: QR valid tetap mengarahkan ke login dan mencatat
        // aktivitas tanpa token mentah.
        $this->get('/qr/'.self::SYNTHETIC_QR_TOKEN)
            ->assertRedirect('/login');

        $log = UserActivityLog::query()
            ->where('module_name', 'machine')
            ->where('action', 'scan_qr')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('Akses mesin melalui QR berhasil.', $log->description);
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, (string) json_encode($log->getAttributes()));
        $this->assertSame($this->machine->id, $log->record_id);
    }

    public function test_qr_invalid_is_rejected_without_raw_token_in_log(): void
    {
        // Skenario B: QR tidak valid tetap ditolak ke machine-not-found dan
        // token sintetis tidak dicatat.
        $this->get('/qr/'.self::SYNTHETIC_INVALID_QR_TOKEN)
            ->assertRedirect('/machine-not-found');

        $log = UserActivityLog::query()
            ->where('module_name', 'machine')
            ->where('action', 'machine_not_found')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('QR mesin tidak valid atau tidak ditemukan.', $log->description);
        $this->assertStringNotContainsString(self::SYNTHETIC_INVALID_QR_TOKEN, (string) json_encode($log->getAttributes()));
    }

    public function test_sensitive_metadata_is_not_persisted_through_activity_log_service(): void
    {
        // Skenario C: password, hash, token, cookie, dan API key tidak
        // tersimpan melalui jalur service.
        $this->actingAsPrime($this->admin);

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-security-test'),
            moduleName: 'security_test',
            action: 'sensitive_metadata',
            description: 'Security metadata test',
            tableName: 'users',
            recordId: $this->admin->id,
            oldValues: $this->sensitiveMetadata(),
            newValues: $this->sensitiveMetadata(),
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'sensitive_metadata')
            ->latest('id')
            ->firstOrFail();

        $encoded = (string) json_encode($log->getAttributes());

        $this->assertStringNotContainsString(self::SYNTHETIC_PASSWORD, $encoded);
        $this->assertStringNotContainsString(self::SYNTHETIC_PASSWORD_HASH, $encoded);
        $this->assertStringNotContainsString(self::SYNTHETIC_API_KEY, $encoded);
        $this->assertStringNotContainsString(self::SYNTHETIC_COOKIE, $encoded);
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, $encoded);
        $this->assertSame([], $log->old_values);
        $this->assertSame([], $log->new_values);
    }

    public function test_nested_sensitive_metadata_does_not_bypass_sanitization(): void
    {
        // Skenario D: informasi sensitif pada nested metadata ikut dibuang,
        // sementara field bisnis sah pada level yang sama tetap tersedia.
        $this->actingAsPrime($this->admin);

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-nested-test'),
            moduleName: 'security_test',
            action: 'nested_metadata',
            description: 'Nested metadata test',
            tableName: 'machines',
            recordId: $this->machine->id,
            newValues: [
                'machine_code' => 'MCH-ACT-001',
                'actions' => [[
                    'id' => 7,
                    'semantic_code' => 'OK',
                    'category' => 'condition',
                    'model_id' => 'synthetic-model',
                    'qr_token' => self::SYNTHETIC_QR_TOKEN,
                    'password' => self::SYNTHETIC_PASSWORD,
                    'api_key' => self::SYNTHETIC_API_KEY,
                    'session_id' => 'synthetic-session',
                ]],
            ],
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'nested_metadata')
            ->latest('id')
            ->firstOrFail();

        $encoded = (string) json_encode($log->new_values);

        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, $encoded);
        $this->assertStringNotContainsString(self::SYNTHETIC_PASSWORD, $encoded);
        $this->assertStringNotContainsString(self::SYNTHETIC_API_KEY, $encoded);
        $this->assertStringNotContainsString('synthetic-session', $encoded);
        $this->assertSame('MCH-ACT-001', $log->new_values['machine_code']);
        $this->assertSame(7, $log->new_values['actions'][0]['id']);
        $this->assertSame('OK', $log->new_values['actions'][0]['semantic_code']);
        $this->assertSame('condition', $log->new_values['actions'][0]['category']);
        $this->assertArrayNotHasKey('qr_token', $log->new_values['actions'][0]);
        $this->assertArrayNotHasKey('password', $log->new_values['actions'][0]);
        $this->assertSame('synthetic-model', $log->new_values['actions'][0]['model_id']);
    }

    public function test_legitimate_business_metadata_keeps_types_and_values(): void
    {
        // Skenario E: metadata bisnis sah tetap tersedia dengan tipe yang benar.
        $this->actingAsPrime($this->admin);

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-business-test'),
            moduleName: 'security_test',
            action: 'business_metadata',
            description: 'Business metadata test',
            tableName: 'machines',
            recordId: $this->machine->id,
            newValues: [
                'machine_code' => 'MCH-ACT-001',
                'machine_name' => 'Activity Machine',
                'location_id' => $this->machine->location_id,
                'is_active' => true,
                'downtime_minutes' => 42,
                'semantic_code' => null,
                'model_id' => 'synthetic-model',
                'credential_configured' => true,
                'attempt_id' => 'attempt-001',
                'category' => 'maintenance',
                'qr_code_path' => 'qr-codes/mch-act-001.svg',
                'effective_live_from' => '2026-12-10',
            ],
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'business_metadata')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('MCH-ACT-001', $log->new_values['machine_code']);
        $this->assertSame($this->machine->location_id, $log->new_values['location_id']);
        $this->assertTrue($log->new_values['is_active']);
        $this->assertSame(42, $log->new_values['downtime_minutes']);
        $this->assertNull($log->new_values['semantic_code']);
        $this->assertSame('synthetic-model', $log->new_values['model_id']);
        $this->assertTrue($log->new_values['credential_configured']);
        $this->assertSame('attempt-001', $log->new_values['attempt_id']);
        $this->assertSame('maintenance', $log->new_values['category']);
        $this->assertSame('qr-codes/mch-act-001.svg', $log->new_values['qr_code_path']);
    }

    public function test_historical_projection_hides_token_without_mutating_record(): void
    {
        // Skenario F: proyeksi baca historis tidak menampilkan token lama,
        // tetapi record asli di database tetap sama.
        $historicalDescription = sprintf('QR token %s not found', self::SYNTHETIC_QR_TOKEN);

        $log = UserActivityLog::query()->create([
            'user_id' => $this->admin->id,
            'actor_type' => 'user',
            'actor_name_snapshot' => 'Admin Activity',
            'module_name' => 'machine',
            'action' => 'machine_not_found',
            'table_name' => 'machines',
            'description' => $historicalDescription,
            'old_values' => [
                'qr_token' => self::SYNTHETIC_QR_TOKEN,
                'machine_code' => 'MCH-ACT-001',
                'password' => self::SYNTHETIC_PASSWORD,
                'nested' => [
                    'api_key' => self::SYNTHETIC_API_KEY,
                    'machine_name' => 'Activity Machine',
                ],
            ],
            'new_values' => [
                'target_url' => 'https://user:secret@example.test/qr/'.self::SYNTHETIC_QR_TOKEN,
                'machine_code' => 'MCH-ACT-001',
            ],
            'created_at' => now(),
        ]);

        $freshLog = UserActivityLog::query()->findOrFail($log->id);
        $safeArray = $freshLog->toSafeArray();
        $rawRow = DB::table('user_activity_logs')->where('id', $log->id)->first();

        $this->assertSame('QR mesin tidak valid atau tidak ditemukan.', $freshLog->safe_description);
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, (string) json_encode($safeArray));
        $this->assertStringNotContainsString(self::SYNTHETIC_PASSWORD, (string) json_encode($safeArray));
        $this->assertStringNotContainsString(self::SYNTHETIC_API_KEY, (string) json_encode($safeArray));
        $this->assertStringNotContainsString('user:secret', (string) json_encode($safeArray));
        $this->assertSame('MCH-ACT-001', $safeArray['old_values']['machine_code']);
        $this->assertSame('Activity Machine', $safeArray['old_values']['nested']['machine_name']);
        $this->assertArrayNotHasKey('qr_token', $safeArray['old_values']);
        $this->assertArrayNotHasKey('target_url', $safeArray['new_values']);
        $this->assertSame($historicalDescription, $rawRow->description);
        $this->assertStringContainsString(self::SYNTHETIC_QR_TOKEN, (string) $rawRow->old_values);
    }

    public function test_control_characters_are_sanitized_to_prevent_log_injection(): void
    {
        // Skenario G: karakter kontrol tidak dipertahankan dalam description
        // maupun metadata bisnis.
        $this->actingAsPrime($this->admin);

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-injection-test'),
            moduleName: 'security_test',
            action: 'log_injection',
            description: "Business\r\n2026-01-01 INFO forged\x00line",
            tableName: 'machines',
            recordId: $this->machine->id,
            newValues: [
                'machine_name' => "Activity\r\nInjected\x1FMachine",
                'machine_code' => 'MCH-ACT-001',
            ],
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'log_injection')
            ->latest('id')
            ->firstOrFail();

        $this->assertStringNotContainsString("\r", (string) $log->description);
        $this->assertStringNotContainsString("\n", (string) $log->description);
        $this->assertStringNotContainsString("\x00", (string) $log->description);
        $this->assertStringNotContainsString("\r", (string) $log->new_values['machine_name']);
        $this->assertStringNotContainsString("\n", (string) $log->new_values['machine_name']);
        $this->assertStringNotContainsString("\x1F", (string) $log->new_values['machine_name']);
        $this->assertSame('Business 2026-01-01 INFO forged line', $log->description);
    }

    public function test_existing_consumer_still_records_business_activity(): void
    {
        // Skenario H: consumer existing tetap tercatat; metadata Machine
        // selain token QR tetap tersedia.
        $this->actingAsPrime($this->admin);

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-consumer-test'),
            moduleName: 'master_mesin',
            action: 'create',
            description: sprintf('Create machine %s', $this->machine->machine_code),
            tableName: 'machines',
            recordId: $this->machine->id,
            newValues: $this->machine->only([
                'location_id',
                'machine_code',
                'machine_name',
                'qr_token',
                'qr_code_path',
                'description',
                'is_active',
            ]),
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'master_mesin')
            ->where('action', 'create')
            ->where('record_id', $this->machine->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('MCH-ACT-001', $log->new_values['machine_code']);
        $this->assertArrayHasKey('qr_code_path', $log->new_values);
        $this->assertArrayNotHasKey('qr_token', $log->new_values);
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, (string) json_encode($log->new_values));
    }

    public function test_sanitization_does_not_create_duplicate_activity_event(): void
    {
        // Skenario I: satu pemanggilan service menghasilkan tepat satu event.
        $this->actingAsPrime($this->admin);
        $before = UserActivityLog::query()->where('module_name', 'security_test')->count();

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-duplicate-test'),
            moduleName: 'security_test',
            action: 'single_event',
            description: 'Single event test',
            tableName: 'machines',
            recordId: $this->machine->id,
            newValues: ['machine_code' => 'MCH-ACT-001'],
        );

        $after = UserActivityLog::query()->where('module_name', 'security_test')->count();

        $this->assertSame($before + 1, $after);
    }

    public function test_failed_activity_write_does_not_create_false_success(): void
    {
        // Skenario J: kegagalan saat menulis audit di dalam transaksi
        // membatalkan event; tidak terbentuk catatan sukses palsu dan
        // semantik transaksi pemanggil tetap dipertahankan.
        $this->actingAsPrime($this->admin);
        $before = UserActivityLog::query()->where('module_name', 'security_test')->count();

        try {
            DB::transaction(function (): void {
                app(ActivityLogService::class)->log(
                    request: $this->activityRequest('/activity-failure-test'),
                    moduleName: 'security_test',
                    action: 'failing_event',
                    description: 'Failing event test',
                    tableName: 'machines',
                    recordId: $this->machine->id,
                    newValues: ['machine_code' => 'MCH-ACT-001'],
                );

                throw new \RuntimeException('Synthetic transaction failure');
            });

            $this->fail('Transaksi sintetis seharusnya gagal.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic transaction failure', $exception->getMessage());
        }

        $after = UserActivityLog::query()->where('module_name', 'security_test')->count();

        $this->assertSame($before, $after);
    }

    public function test_default_serialization_does_not_expose_raw_historical_values(): void
    {
        // Serialization default memakai proyeksi aman tanpa memutasi record.
        $log = UserActivityLog::query()->create([
            'user_id' => $this->admin->id,
            'actor_type' => 'user',
            'actor_name_snapshot' => 'Admin Activity',
            'module_name' => 'machine',
            'action' => 'machine_not_found',
            'table_name' => 'machines',
            'description' => sprintf('QR token %s not found', self::SYNTHETIC_QR_TOKEN),
            'old_values' => [
                'qr_token' => self::SYNTHETIC_QR_TOKEN,
                'machine_code' => 'MCH-ACT-001',
            ],
            'new_values' => [
                'target_url' => 'https://user:secret@example.test/qr/'.self::SYNTHETIC_QR_TOKEN,
                'machine_name' => 'Activity Machine',
            ],
            'created_at' => now(),
        ]);

        $freshLog = UserActivityLog::query()->findOrFail($log->id);
        $array = $freshLog->toArray();
        $json = $freshLog->toJson();
        $collectionJson = UserActivityLog::query()->whereKey($log->id)->get()->toJson();

        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, (string) json_encode($array));
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, (string) $json);
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, (string) $collectionJson);
        $this->assertStringNotContainsString('user:secret', (string) $json);
        $this->assertSame('QR mesin tidak valid atau tidak ditemukan.', $array['safe_description']);
        $this->assertSame('MCH-ACT-001', $array['safe_old_values']['machine_code']);
        $this->assertSame('Activity Machine', $array['safe_new_values']['machine_name']);
        $this->assertArrayNotHasKey('qr_token', $array['safe_old_values']);
        $this->assertArrayNotHasKey('target_url', $array['safe_new_values']);
        $this->assertSame('MCH-ACT-001', $freshLog->toSafeArray()['old_values']['machine_code']);
        $this->assertStringContainsString(self::SYNTHETIC_QR_TOKEN, (string) DB::table('user_activity_logs')->where('id', $log->id)->value('old_values'));
    }

    public function test_machine_access_invalid_code_does_not_persist_raw_input(): void
    {
        // Kode mesin manual yang tidak valid tidak disimpan mentah ke log.
        $this->actingAsPrime($this->operator);

        $response = $this->from('/machine-access')->post('/machine-access', ['machine_code' => 'SECRET-CODE-001']);
        $response->assertRedirect('/machine-access')->assertSessionHasErrors('machine_code');

        $log = UserActivityLog::query()
            ->where('module_name', 'machine')
            ->where('action', 'machine_not_found')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('Kode mesin manual tidak ditemukan.', $log->description);
        $this->assertStringNotContainsString('SECRET-CODE-001', (string) json_encode($log->getAttributes()));
    }

    public function test_access_denied_log_uses_safe_route_name_instead_of_request_path(): void
    {
        // Path berisi token tidak dimasukkan ke description; nama route aman.
        $request = $this->activityRequest('/qr/'.self::SYNTHETIC_QR_TOKEN);
        $request->setRouteResolver(fn () => new class
        {
            public function getName(): string
            {
                return 'qr.redirect';
            }
        });
        $request->setUserResolver(fn (): User => $this->admin);
        $this->actingAsPrime($this->admin);

        app(EnsurePrimeRole::class)->handle(
            $request,
            fn () => response('unexpected'),
            'operator',
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'authorization')
            ->where('action', 'access_denied')
            ->latest('id')
            ->firstOrFail();

        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, (string) json_encode($log->getAttributes()));
        $this->assertSame('Role admin ditolak pada rute qr.redirect.', $log->description);
    }

    public function test_machine_service_snapshot_does_not_include_qr_token(): void
    {
        // Snapshot audit tidak mengirim token; metadata sah dan persistence tetap.
        $this->actingAsPrime($this->admin);

        $machine = app(MachineService::class)->create(
            $this->activityRequest('/master/machines'),
            [
                'location_id' => $this->machine->location_id,
                'machine_code' => 'MCH-ACT-002',
                'machine_name' => 'Second Activity Machine',
                'description' => 'Mesin kedua untuk pengujian audit',
                'is_active' => true,
            ],
        );

        $this->assertNotEmpty($machine->qr_token);

        $log = UserActivityLog::query()
            ->where('module_name', 'master_mesin')
            ->where('action', 'create')
            ->where('record_id', $machine->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertStringNotContainsString((string) $machine->qr_token, (string) json_encode($log->getAttributes()));
        $this->assertSame('MCH-ACT-002', $log->new_values['machine_code']);
        $this->assertSame('Second Activity Machine', $log->new_values['machine_name']);
        $this->assertArrayNotHasKey('qr_token', $log->new_values);
        $this->assertArrayHasKey('qr_code_path', $log->new_values);
    }

    public function test_historical_manual_code_and_token_paths_are_redacted_in_default_serialization(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'access_denied',
            'description' => 'Manual machine code SECRET-CODE-002 not found; denied at /qr/'.self::SYNTHETIC_QR_TOKEN.'?next=1',
            'new_values' => [
                'qr_code_path' => 'qr-codes/'.self::SYNTHETIC_QR_TOKEN.'.svg',
                'machine_name' => 'Activity Machine',
            ],
            'created_at' => now(),
        ]);

        $serialized = $log->toJson();

        $this->assertStringNotContainsString('SECRET-CODE-002', $serialized);
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, $serialized);
        $this->assertSame('Activity Machine', $log->safe_new_values['machine_name']);
    }

    public function test_historical_metadata_projection_stops_at_a_bounded_depth(): void
    {
        $nested = ['machine_name' => 'Activity Machine'];
        for ($depth = 0; $depth < 12; $depth++) {
            $nested = ['actions' => [$nested]];
        }

        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'security_test',
            'action' => 'deep_historical_metadata',
            'old_values' => $nested,
            'created_at' => now(),
        ]);

        $this->assertLessThanOrEqual(5, $this->arrayDepth($log->safe_old_values));
    }

    public function test_write_sanitizer_discards_scalar_values_in_metadata_lists(): void
    {
        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-list-test'),
            moduleName: 'security_test',
            action: 'scalar_list_entry',
            newValues: [
                'actions' => [
                    ['id' => 1, 'semantic_code' => 'OK'],
                    'SECRET-LIST-ENTRY',
                ],
            ],
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'scalar_list_entry')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame([['id' => 1, 'semantic_code' => 'OK']], $log->new_values['actions']);
        $this->assertStringNotContainsString('SECRET-LIST-ENTRY', (string) json_encode($log->new_values));
    }

    public function test_invalid_utf8_with_control_characters_is_sanitized_on_write(): void
    {
        // UTF-8 tidak valid tidak boleh melewatkan CR/LF/NUL ke penyimpanan.
        $this->actingAsPrime($this->admin);

        $request = $this->activityRequest('/activity-utf8-test');
        $request->headers->set('User-Agent', "Bad\xFF\xFEAgent\r\n2026-01-01 INFO forged\x00line");

        app(ActivityLogService::class)->log(
            request: $request,
            moduleName: 'security_test',
            action: 'invalid_utf8',
            description: "Business\xFF\xFE\r\nInjected\x00Line",
            newValues: ['machine_name' => "Activity\xFFMachine\x00Name"],
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'invalid_utf8')
            ->latest('id')
            ->firstOrFail();

        $encoded = (string) json_encode($log->getAttributes());
        $this->assertTrue(mb_check_encoding((string) $log->description, 'UTF-8'));
        $this->assertStringNotContainsString("\r", (string) $log->description);
        $this->assertStringNotContainsString("\n", (string) $log->description);
        $this->assertStringNotContainsString("\x00", (string) $log->description);
        $this->assertStringNotContainsString("\x00", (string) $log->user_agent);
        $this->assertStringNotContainsString("\xFF", $encoded);
        $this->assertStringNotContainsString("\xFE", $encoded);
        $this->assertStringNotContainsString("\x00", (string) $log->new_values['machine_name']);
    }

    public function test_historical_qr_url_with_and_without_query_is_fully_redacted(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'machine',
            'action' => 'historical_qr_url',
            'description' => 'Saw https://prime-google.test/qr/'.self::SYNTHETIC_QR_TOKEN.'?token=synthetic-query-secret and https://prime-google.test/qr/'.self::SYNTHETIC_INVALID_QR_TOKEN,
            'created_at' => now(),
        ]);

        $serialized = (string) $log->safe_description;

        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, $serialized);
        $this->assertStringNotContainsString(self::SYNTHETIC_INVALID_QR_TOKEN, $serialized);
        $this->assertStringNotContainsString('synthetic-query-secret', $serialized);
        $this->assertStringNotContainsString('[URL disembunyikan] disembunyikan]', $serialized);
        $this->assertStringContainsString('[URL disembunyikan]', $serialized);
    }

    public function test_historical_query_credentials_and_short_tokens_are_redacted(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'historical_query_credential',
            'description' => 'Login https://x.test/login?TOKEN=synthetic-case-secret&PASSWORD=synthetic-pass-secret denied with qr-mch-001',
            'new_values' => ['selected' => ['qr-mch-001']],
            'created_at' => now(),
        ]);

        $serialized = $log->toJson();

        $this->assertStringNotContainsString('synthetic-case-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-pass-secret', $serialized);
        $this->assertStringNotContainsString('qr-mch-001', $serialized);
    }

    public function test_historical_scheme_less_url_nested_query_and_trailing_newline_are_redacted(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'historical_scheme_less_url',
            'description' => 'Hit //host.test/qr/qr-01arzndektsv4rrffq69g56fa?token=synthetic-scheme-less-secret and https://x.test/login?user[password]=synthetic-nested-secret',
            'new_values' => [
                'machine_code' => "ABC-123\n",
            ],
            'created_at' => now(),
        ]);

        $serialized = $log->toJson();

        $this->assertStringNotContainsString('synthetic-scheme-less-secret', $serialized);
        $this->assertStringNotContainsString('qr-01arzndektsv4rrffq69g56fa', $serialized);
        $this->assertStringNotContainsString('synthetic-nested-secret', $serialized);
        $this->assertStringNotContainsString("ABC-123\n", $serialized);
    }

    public function test_historical_token_shaped_machine_code_and_benign_scheme_less_url(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'machine',
            'action' => 'historical_token_shaped_code',
            'description' => 'Docs //docs.test/handbook/machines',
            'new_values' => [
                'machine_code' => 'qr-01arzndektsv4rrffq69g56fa',
                'machine_name' => 'Activity Machine',
            ],
            'created_at' => now(),
        ]);

        $this->assertStringNotContainsString('qr-01arzndektsv4rrffq69g56fa', $log->toJson());
        $this->assertStringContainsString('//docs.test/handbook/machines', $log->safe_description);
    }

    public function test_historical_long_business_identifiers_are_preserved(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'machine',
            'action' => 'historical_business_identity',
            'new_values' => [
                'machine_code' => 'MCH-VERY-LONG-MACHINE-CODE-001',
                'qr_code_path' => 'qr-codes/mch-very-long-machine-code-001.svg',
                'revision_id' => '0192f7ca-1234-7abc-9def-0123456789ab',
            ],
            'created_at' => now(),
        ]);

        $this->assertSame('MCH-VERY-LONG-MACHINE-CODE-001', $log->safe_new_values['machine_code']);
        $this->assertSame('qr-codes/mch-very-long-machine-code-001.svg', $log->safe_new_values['qr_code_path']);
        $this->assertSame('0192f7ca-1234-7abc-9def-0123456789ab', $log->safe_new_values['revision_id']);
    }

    public function test_historical_business_field_with_credential_value_is_still_sanitized(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'machine',
            'action' => 'historical_business_credential',
            'new_values' => [
                'machine_code' => 'https://user:secret@example.test/qr/'.self::SYNTHETIC_QR_TOKEN,
                'qr_code_path' => "Bad\x00Path\r\nInjected",
            ],
            'created_at' => now(),
        ]);

        $serialized = (string) json_encode($log->safe_new_values);

        $this->assertStringNotContainsString('user:secret', $serialized);
        $this->assertStringNotContainsString(self::SYNTHETIC_QR_TOKEN, $serialized);
        $this->assertStringNotContainsString("\x00", $serialized);
        $this->assertStringNotContainsString("\r", $serialized);
        $this->assertStringNotContainsString("\n", $serialized);
    }

    public function test_historical_relative_qr_urls_with_credentials_are_fully_redacted(): void
    {
        // Relative QR URL historis harus hilang utuh termasuk query/fragment.
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'historical_relative_qr_credential',
            'description' => 'Seek /qr-codes/qr-synthetic-relative-003.svg?password=synthetic-pass-secret and qr/qr-synthetic-relative-004?token=synthetic-bare-secret and /qr/qr-synthetic-relative-007?%74oken=synthetic-encoded-secret and /qr/qr-synthetic-relative-008#token=synthetic-fragment-secret',
            'new_values' => [
                'qr_code_path' => 'qr-codes/mch-very-long-machine-code-001.svg',
                'machine_name' => 'Activity Machine',
            ],
            'old_values' => [
                'note' => 'see /qr/qr-synthetic-relative-009?api_key=synthetic-old-secret',
            ],
            'created_at' => now(),
        ]);

        $serialized = $log->toJson();

        $this->assertStringNotContainsString('synthetic-pass-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-bare-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-encoded-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-fragment-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-old-secret', $serialized);
        $this->assertStringNotContainsString('qr-synthetic-relative', $serialized);
        $this->assertSame('qr-codes/mch-very-long-machine-code-001.svg', $log->safe_new_values['qr_code_path']);
    }

    public function test_historical_relative_qr_urls_after_brackets_colons_and_wrappers_are_fully_redacted(): void
    {
        // Bentuk bracket, colon, pass pendek, dan next bersarang tetap tidak
        // boleh menyisakan credential setelah segmen QR disembunyikan.
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'historical_relative_qr_wrapper_credential',
            'description' => '[/qr/qr-synthetic-relative-010?password=synthetic-bracket-secret] see:qr/qr-synthetic-relative-011?password=synthetic-colon-secret /qr/qr-synthetic-relative-012?pass=synthetic-pass-short-secret /qr/qr-synthetic-relative-013?next=/login?password=synthetic-next-secret',
            'created_at' => now(),
        ]);

        $serialized = (string) $log->safe_description;

        $this->assertStringNotContainsString('synthetic-bracket-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-colon-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-pass-short-secret', $serialized);
        $this->assertStringNotContainsString('synthetic-next-secret', $serialized);
        $this->assertStringNotContainsString('qr-synthetic-relative', $serialized);
    }

    public function test_historical_relative_qr_url_redacts_later_encoded_nested_credential_pairs(): void
    {
        // Semua pasangan query bersarang diperiksa meski separator-nya ter-encode.
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'historical_relative_qr_nested_credential',
            'description' => '/qr/qr-synthetic-relative-014?next=/x?foo=1%26password=short-secret and /qr/qr-synthetic-relative-015?next=/x?foo%26token=tiny',
            'created_at' => now(),
        ]);

        $serialized = (string) $log->safe_description;

        $this->assertStringNotContainsString('short-secret', $serialized);
        $this->assertStringNotContainsString('tiny', $serialized);
        $this->assertStringNotContainsString('qr-synthetic-relative', $serialized);
    }

    public function test_historical_relative_qr_url_redacts_credentials_nested_multiple_levels(): void
    {
        // URL tujuan dapat membungkus URL lain beberapa tingkat.
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'historical_relative_qr_deeply_nested_credential',
            'description' => '/qr/qr-synthetic-relative-016?next=/x?next=/y?password=abc123',
            'created_at' => now(),
        ]);

        $serialized = (string) $log->safe_description;

        $this->assertStringNotContainsString('abc123', $serialized);
        $this->assertStringNotContainsString('qr-synthetic-relative-016', $serialized);
    }

    public function test_historical_relative_qr_url_redacts_double_encoded_nested_credentials(): void
    {
        // Separator query dapat ter-encode lebih dari satu kali pada URL nested.
        $log = UserActivityLog::query()->create([
            'actor_type' => 'system',
            'module_name' => 'authorization',
            'action' => 'historical_relative_qr_double_encoded_credential',
            'description' => '/qr/qr-synthetic-relative-017?next=/x?foo=1%2526password=abc123',
            'created_at' => now(),
        ]);

        $serialized = (string) $log->safe_description;

        $this->assertStringNotContainsString('abc123', $serialized);
        $this->assertStringNotContainsString('qr-synthetic-relative-017', $serialized);
    }

    public function test_write_sanitizer_sanitizes_string_backed_enums_and_preserves_int_enums(): void
    {
        // Enum string harus mengikuti sanitasi string; enum int tetap integer.
        $this->actingAsPrime($this->admin);

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-enum-test'),
            moduleName: 'security_test',
            action: 'backed_enums',
            newValues: [
                'machine_name' => TargetedStringEnum::Dirty,
                'machine_code' => TargetedStringEnum::InvalidUtf8,
                'location_code' => TargetedStringEnum::Long,
                'status' => TargetedStringEnum::Normal,
                'machine_id' => TargetedIntEnum::Seven,
            ],
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'backed_enums')
            ->latest('id')
            ->firstOrFail();

        $this->assertStringNotContainsString("\r", (string) $log->new_values['machine_name']);
        $this->assertStringNotContainsString("\n", (string) $log->new_values['machine_name']);
        $this->assertStringNotContainsString("\x00", (string) $log->new_values['machine_name']);
        $this->assertTrue(mb_check_encoding((string) $log->new_values['machine_code'], 'UTF-8'));
        $this->assertStringNotContainsString("\xFF", (string) $log->new_values['machine_code']);
        $this->assertLessThanOrEqual(1000, mb_strlen((string) $log->new_values['location_code'], 'UTF-8'));
        $this->assertSame('normal_status', $log->new_values['status']);
        $this->assertSame(7, $log->new_values['machine_id']);
    }

    public function test_default_serialization_hides_raw_actor_and_user_agent(): void
    {
        $log = UserActivityLog::query()->create([
            'actor_type' => 'user',
            'actor_name_snapshot' => "Admin\x01SecretActor",
            'module_name' => 'authorization',
            'action' => 'access_denied',
            'description' => 'Denied',
            'user_agent' => 'UA-Agent/1.0 token=synthetic-user-agent-secret',
            'created_at' => now(),
        ]);

        $array = $log->toArray();
        $json = $log->toJson();
        $collectionJson = UserActivityLog::query()->whereKey($log->id)->get()->toJson();
        $safe = $log->toSafeArray();

        $this->assertArrayNotHasKey('actor_name_snapshot', $array);
        $this->assertArrayNotHasKey('user_agent', $array);
        $this->assertArrayHasKey('safe_actor_name_snapshot', $array);
        $this->assertStringNotContainsString('synthetic-user-agent-secret', $json.$collectionJson.(string) json_encode($safe));
        $this->assertStringNotContainsString("\x01", $json);
        $this->assertArrayNotHasKey('user_agent', $safe);
        $this->assertStringContainsString('synthetic-user-agent-secret', (string) DB::table('user_activity_logs')->where('id', $log->id)->value('user_agent'));
    }

    public function test_write_sanitizer_handles_unsupported_objects_without_error(): void
    {
        $this->actingAsPrime($this->admin);

        app(ActivityLogService::class)->log(
            request: $this->activityRequest('/activity-object-test'),
            moduleName: 'security_test',
            action: 'unsupported_object',
            newValues: [
                'machine_name' => new \stdClass,
                'machine_code' => 'MCH-ACT-001',
            ],
        );

        $log = UserActivityLog::query()
            ->where('module_name', 'security_test')
            ->where('action', 'unsupported_object')
            ->latest('id')
            ->firstOrFail();

        $this->assertNull($log->new_values['machine_name']);
        $this->assertSame('MCH-ACT-001', $log->new_values['machine_code']);
    }

    public function test_machine_delete_snapshot_does_not_send_qr_token(): void
    {
        $this->actingAsPrime($this->admin);

        $machine = Machine::query()->create([
            'location_id' => $this->machine->location_id,
            'machine_code' => 'MCH-ACT-DELETE',
            'machine_name' => 'Deletable Activity Machine',
            'qr_token' => 'qr-synthetic-delete-token',
            'is_active' => true,
        ]);

        $deleted = app(MachineService::class)->delete($this->activityRequest('/master/machines/'.$machine->id), $machine);

        $this->assertTrue($deleted);

        $log = UserActivityLog::query()
            ->where('module_name', 'master_mesin')
            ->where('action', 'delete')
            ->where('record_id', $machine->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertStringNotContainsString('qr-synthetic-delete-token', (string) json_encode($log->getAttributes()));
        $this->assertSame('MCH-ACT-DELETE', $log->old_values['machine_code']);
        $this->assertArrayHasKey('qr_code_path', $log->old_values);
        $this->assertArrayNotHasKey('qr_token', $log->old_values);
    }

    private function arrayDepth(array $values): int
    {
        $depth = 1;

        foreach ($values as $value) {
            if (is_array($value)) {
                $depth = max($depth, 1 + $this->arrayDepth($value));
            }
        }

        return $depth;
    }

    private function activityRequest(string $uri): Request
    {
        $request = Request::create($uri, 'POST');
        $request->setLaravelSession(app('session.store'));

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function sensitiveMetadata(): array
    {
        return [
            'password' => self::SYNTHETIC_PASSWORD,
            'password_hash' => self::SYNTHETIC_PASSWORD_HASH,
            'new_password' => self::SYNTHETIC_PASSWORD,
            'temporary_password' => self::SYNTHETIC_PASSWORD,
            'access_token' => 'synthetic-access-token',
            'refresh_token' => 'synthetic-refresh-token',
            'qr_token' => self::SYNTHETIC_QR_TOKEN,
            'session_id' => 'synthetic-session-id',
            'cookie' => self::SYNTHETIC_COOKIE,
            'csrf_token' => 'synthetic-csrf-token',
            'authorization' => 'Bearer synthetic-token',
            'api_key' => self::SYNTHETIC_API_KEY,
            'database_credential' => 'synthetic-db-credential',
            'credential' => 'synthetic-credential',
            'url' => 'https://user:secret@example.test/path?token=synthetic',
            'request_payload' => ['raw' => 'synthetic payload'],
        ];
    }
}

/**
 * Fixture sintetis untuk membuktikan string-backed enum melewati
 * sanitasi teks yang sama dengan string biasa, sedangkan enum int
 * tetap dipertahankan sebagai integer.
 */
enum TargetedStringEnum: string
{
    case Dirty = "bad\r\n\x00value";

    case InvalidUtf8 = "bad\xFFvalue";

    case Long = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    case Normal = 'normal_status';
}

enum TargetedIntEnum: int
{
    case Seven = 7;
}
