<?php

namespace Tests\Feature\Settings;

use App\Models\AiProviderConfiguration;
use App\Models\AiProviderConfigurationRevision;
use App\Models\GuestSession;
use App\Models\KnowledgeDocument;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\AI\AiEndpointPinner;
use App\Services\AI\KnowledgeDocumentService;
use App\Services\AI\VectorStore\RetrievalQuery;
use App\Services\AI\VectorStore\VectorSpace;
use App\Services\AI\VectorStore\VectorStore;
use App\Services\Auth\ActivityLogPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Feature test Riwayat Aktivitas V1 (TASK-19.03).
 *
 * Memverifikasi kontrak backend beku: authorization Admin, filter sebelum
 * pagination, outcome eksplisit per producer, proyeksi aman tanpa secret
 * historis, producer login gagal anonim, publikasi SOP once-only dengan
 * rollback correctness, dan retensi 365 hari pada database test terisolasi.
 */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    private const SECRET = 'synthetic-secret-value-001';

    private const SHORT_CREDENTIAL = 's3cr3t!X9';

    private const ALPHABETIC_CREDENTIAL = 'huntertwo';

    private const EMBEDDED_SECRET = 'kunci aktif: Synthetic-Embedded-9z!';

    private const PASSWORD_MARKER = 'Synthetic-Password-001!';

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create([
            'name' => 'Admin Riwayat',
            'username' => 'admin.riwayat',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
            'manage_ai' => false,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator Riwayat',
            'username' => 'operator.riwayat',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
    }

    /**
     * Buat satu baris activity log langsung (fixture presenter/filter).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function logRow(array $overrides = []): UserActivityLog
    {
        return UserActivityLog::query()->create(array_merge([
            'actor_type' => 'user',
            'user_id' => $this->admin->id,
            'actor_name_snapshot' => 'Admin Riwayat',
            'module_name' => 'auth',
            'action' => 'login',
            'description' => 'admin login success',
            'created_at' => now(),
        ], $overrides));
    }

    public function test_admin_without_manage_ai_can_open_list_and_detail(): void
    {
        $log = $this->logRow();

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->component('Settings/ActivityLogs/Index')
                ->has('activities.data')
                ->where('activities.per_page', 25)
                ->where('filters.period', 'today')
                ->has('filterOptions.users')
                ->has('filterOptions.modules'),
            );

        $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$log->id)
            ->assertOk()
            ->assertJsonPath('id', $log->id)
            ->assertJsonPath('module.code', 'auth')
            ->assertJsonPath('action.code', 'login')
            ->assertJsonPath('outcome', 'success');
    }

    public function test_operator_and_guest_cannot_open_list_or_detail(): void
    {
        $log = $this->logRow();

        $this->actingAsPrime($this->operator)
            ->get('/settings/activity-logs')
            ->assertRedirect('/403');

        // List tetap melalui middleware role existing (redirect HTML),
        // sedangkan detail JSON berada di luar grup role sehingga operator
        // menerima 403 generik tanpa data plus satu baris audit ditolak.
        $this->actingAsPrime($this->operator)
            ->getJson('/settings/activity-logs/'.$log->id)
            ->assertForbidden()
            ->assertJsonMissingPath('data')
            ->assertJsonPath('message', 'Akses ditolak.');

        // Dua baris audit: satu dari middleware role pada request list,
        // satu dari controller pada jalur detail JSON.
        $this->assertSame(2, UserActivityLog::query()
            ->where('module_name', 'authorization')
            ->where('action', 'access_denied')
            ->count());
    }

    public function test_guest_session_cannot_open_list_or_detail(): void
    {
        $log = $this->logRow();
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Visitor Riwayat',
            'session_id' => 'guest-session-riwayat',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ]);

        // Sesi tamu PRIME lolos prime.auth sebagai identitas tamu, tetapi
        // list tetap ditolak middleware role admin (redirect HTML).
        $this->get('/settings/activity-logs')->assertRedirect('/403');

        // Detail JSON berada di luar grup role; tamu menerima 403 generik
        // tanpa data, sama seperti operator.
        $this->getJson('/settings/activity-logs/'.$log->id)
            ->assertForbidden()
            ->assertJsonMissingPath('data')
            ->assertJsonPath('message', 'Akses ditolak.');

        // Dua baris audit: middleware role pada list dan controller pada
        // detail, masing-masing untuk aktor tamu.
        $this->assertSame(2, UserActivityLog::query()
            ->where('module_name', 'authorization')
            ->where('action', 'access_denied')
            ->where('actor_type', 'guest')
            ->count());
    }

    /**
     * Kredensial sintetis pendek dan yang tertanam dalam teks bebas tidak
     * boleh keluar melalui summary, detail, maupun opsi filter. Nilai
     * boolean, angka, dan enum yang dapat dibuktikan aman tetap terbaca,
     * sedangkan teks bebas historis selalu diganti "Disembunyikan".
     */
    public function test_historical_free_text_credentials_never_appear_in_any_projection(): void
    {
        $shortRow = $this->logRow([
            'module_name' => 'pengaturan_user',
            'action' => 'update',
            'description' => 'Edit user '.self::SHORT_CREDENTIAL,
            'actor_name_snapshot' => self::SHORT_CREDENTIAL,
            'old_values' => ['name' => 'Nama Lama Aman'],
            'new_values' => [
                'name' => self::SHORT_CREDENTIAL,
                'role' => 'admin',
                'is_active' => true,
                'manage_ai' => false,
            ],
        ]);
        $knownCodeRow = $this->logRow([
            'module_name' => 'master_action',
            'action' => 'update',
            'description' => 'Update action '.self::ALPHABETIC_CREDENTIAL,
            'actor_name_snapshot' => self::ALPHABETIC_CREDENTIAL,
            'new_values' => [
                'semantic_code' => self::ALPHABETIC_CREDENTIAL,
                'version' => self::ALPHABETIC_CREDENTIAL,
                'machine_code' => self::ALPHABETIC_CREDENTIAL,
                'model_id' => self::ALPHABETIC_CREDENTIAL,
                'category' => 'condition',
            ],
        ]);
        $validSemanticRow = $this->logRow([
            'module_name' => 'master_action',
            'action' => 'update',
            'new_values' => [
                'semantic_code' => 'ok',
                'category' => 'maintenance',
            ],
        ]);
        $embeddedRow = $this->logRow([
            'module_name' => 'master_mesin',
            'action' => 'update',
            'description' => 'Update machine '.self::EMBEDDED_SECRET,
            'actor_name_snapshot' => self::EMBEDDED_SECRET,
            'new_values' => [
                'machine_name' => self::EMBEDDED_SECRET,
                'machine_code' => 'MCH-009',
                'status' => 'rahasia-terlarang',
                'downtime_minutes' => 0,
                'is_active' => false,
            ],
        ]);
        $unknownRow = $this->logRow([
            'module_name' => 'mod_asing_'.self::SHORT_CREDENTIAL,
            'action' => 'aksi_asing',
            'description' => self::EMBEDDED_SECRET,
            'new_values' => [
                'name' => self::EMBEDDED_SECRET,
                'status' => 'open',
                'semantic_code' => self::ALPHABETIC_CREDENTIAL,
                'machine_code' => self::ALPHABETIC_CREDENTIAL,
                'version' => self::ALPHABETIC_CREDENTIAL,
                'revision_number' => 7,
            ],
        ]);
        $oneSidedNullRow = $this->logRow([
            'module_name' => 'mod_asing_'.self::SHORT_CREDENTIAL,
            'action' => 'aksi_asing',
            'description' => self::EMBEDDED_SECRET,
            'new_values' => [
                'version' => null,
            ],
        ]);
        $connectionTestRow = $this->logRow([
            'module_name' => 'ai_provider_configuration',
            'action' => 'connection_test',
            'actor_name_snapshot' => self::ALPHABETIC_CREDENTIAL,
            'new_values' => [
                'category' => 'timeout',
                'attempt_id' => '550e8400-e29b-41d4-a716-446655440000',
                'final_state' => 'failed',
            ],
        ]);
        $pmCategoryRow = $this->logRow([
            'module_name' => 'master_action',
            'action' => 'update',
            'new_values' => [
                'category' => 'timeout',
            ],
        ]);
        $unsafeOptionUser = User::forceCreate([
            'name' => self::ALPHABETIC_CREDENTIAL,
            'username' => 'pengguna.opsi.tidak.aman',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $detail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$shortRow->id)
            ->assertOk()
            ->json();
        $detailEncoded = json_encode($detail);
        $this->assertStringNotContainsString(self::SHORT_CREDENTIAL, $detailEncoded);
        $this->assertStringNotContainsString('Nama Lama Aman', $detailEncoded);
        $this->assertSame('Admin Riwayat', $detail['actor']['name']);
        $this->assertSame('Admin', $detail['actor']['role_label']);
        $this->assertSame('current_account', $detail['actor']['identity_kind']);

        $changesByField = [];
        foreach ($detail['changes'] as $change) {
            $changesByField[$change['field']] = $change;
        }
        $this->assertSame('Disembunyikan', $changesByField['name']['before']);
        $this->assertSame('Disembunyikan', $changesByField['name']['after']);
        $this->assertSame('admin', $changesByField['role']['after']);
        $this->assertTrue($changesByField['is_active']['after']);
        $this->assertFalse($changesByField['manage_ai']['after']);

        $knownCodeDetail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$knownCodeRow->id)
            ->assertOk()
            ->json();
        $knownCodeEncoded = json_encode($knownCodeDetail);
        $this->assertStringNotContainsString(self::ALPHABETIC_CREDENTIAL, $knownCodeEncoded);
        $knownCodeChanges = [];
        foreach ($knownCodeDetail['changes'] as $change) {
            $knownCodeChanges[$change['field']] = $change;
        }
        $this->assertSame('Disembunyikan', $knownCodeChanges['semantic_code']['after']);
        $this->assertSame('Disembunyikan', $knownCodeChanges['version']['after']);
        $this->assertSame('Disembunyikan', $knownCodeChanges['machine_code']['after']);
        $this->assertSame('Disembunyikan', $knownCodeChanges['model_id']['after']);
        $this->assertSame('condition', $knownCodeChanges['category']['after']);
        $this->assertSame('Admin Riwayat', $knownCodeDetail['actor']['name']);
        $this->assertSame('Admin', $knownCodeDetail['actor']['role_label']);

        $validSemanticDetail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$validSemanticRow->id)
            ->assertOk()
            ->json();
        $validSemanticChanges = [];
        foreach ($validSemanticDetail['changes'] as $change) {
            $validSemanticChanges[$change['field']] = $change;
        }
        $this->assertSame('ok', $validSemanticChanges['semantic_code']['after']);
        $this->assertSame('maintenance', $validSemanticChanges['category']['after']);

        $embeddedDetail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$embeddedRow->id)
            ->assertOk()
            ->json();
        $embeddedEncoded = json_encode($embeddedDetail);
        $this->assertStringNotContainsString('Synthetic-Embedded-9z!', $embeddedEncoded);
        $this->assertStringNotContainsString('rahasia-terlarang', $embeddedEncoded);
        $embeddedChanges = [];
        foreach ($embeddedDetail['changes'] as $change) {
            $embeddedChanges[$change['field']] = $change;
        }
        $this->assertSame('Disembunyikan', $embeddedChanges['machine_name']['after']);
        $this->assertSame('Disembunyikan', $embeddedChanges['status']['after']);
        $this->assertSame('Disembunyikan', $embeddedChanges['machine_code']['after']);
        $this->assertSame(0, $embeddedChanges['downtime_minutes']['after']);
        $this->assertFalse($embeddedChanges['is_active']['after']);
        $this->assertSame('Admin Riwayat', $embeddedDetail['actor']['name']);
        $this->assertSame('Admin', $embeddedDetail['actor']['role_label']);

        $unknownDetail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$unknownRow->id)
            ->assertOk()
            ->json();
        $unknownEncoded = json_encode($unknownDetail);
        $this->assertStringNotContainsString('Synthetic-Embedded-9z!', $unknownEncoded);
        $this->assertStringNotContainsString(self::SHORT_CREDENTIAL, $unknownEncoded);
        $this->assertStringNotContainsString(self::ALPHABETIC_CREDENTIAL, $unknownEncoded);
        $this->assertSame('unknown', $unknownDetail['outcome']);
        $this->assertSame('unknown_module', $unknownDetail['module']['code']);
        $this->assertSame('unknown_action', $unknownDetail['action']['code']);
        $unknownChanges = [];
        foreach ($unknownDetail['changes'] as $change) {
            $unknownChanges[$change['field']] = $change;
        }
        $this->assertSame('Disembunyikan', $unknownChanges['name']['after']);
        $this->assertSame('open', $unknownChanges['status']['after']);
        $this->assertSame('Disembunyikan', $unknownChanges['semantic_code']['after']);
        $this->assertSame('Disembunyikan', $unknownChanges['machine_code']['after']);
        $this->assertSame('Disembunyikan', $unknownChanges['version']['after']);
        $this->assertSame(7, $unknownChanges['revision_number']['after']);

        $oneSidedDetail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$oneSidedNullRow->id)
            ->assertOk()
            ->json();
        $oneSidedChanges = [];
        foreach ($oneSidedDetail['changes'] as $change) {
            $oneSidedChanges[$change['field']] = $change;
        }
        $this->assertArrayHasKey('version', $oneSidedChanges);
        $this->assertNull($oneSidedChanges['version']['before']);
        $this->assertNull($oneSidedChanges['version']['after']);

        $connectionDetail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$connectionTestRow->id)
            ->assertOk()
            ->json();
        $connectionChanges = [];
        foreach ($connectionDetail['changes'] as $change) {
            $connectionChanges[$change['field']] = $change;
        }
        $this->assertSame('timeout', $connectionChanges['category']['after']);
        $this->assertSame('550e8400-e29b-41d4-a716-446655440000', $connectionChanges['attempt_id']['after']);
        $this->assertArrayNotHasKey('final_state', $connectionChanges);
        $this->assertSame('failed', $connectionDetail['outcome']);
        $this->assertStringNotContainsString(self::ALPHABETIC_CREDENTIAL, json_encode($connectionDetail));

        $pmCategoryDetail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$pmCategoryRow->id)
            ->assertOk()
            ->json();
        $pmCategoryChanges = [];
        foreach ($pmCategoryDetail['changes'] as $change) {
            $pmCategoryChanges[$change['field']] = $change;
        }
        $this->assertSame('Disembunyikan', $pmCategoryChanges['category']['after']);

        // Record asli di database tidak diubah oleh proyeksi aman.
        $this->assertSame(self::SHORT_CREDENTIAL, $shortRow->fresh()->new_values['name']);
        $this->assertDatabaseHas('user_activity_logs', ['id' => $shortRow->id]);

        // Summary list memakai identitas akun existing. Opsi pengguna juga
        // memakai nama akun existing yang aman dengan label role; teks
        // historis tetap tidak pernah keluar.
        $list = $this->actingAsPrime($this->admin)->get('/settings/activity-logs');
        $listProps = $list->viewData('page')['props'];
        $listEncoded = json_encode([$listProps['activities']['data'], $listProps['filterOptions']]);
        $this->assertStringNotContainsString(self::SHORT_CREDENTIAL, $listEncoded);
        // huntertwo pada test ini adalah nama akun existing sintetis, bukan
        // credential historis; namanya memang tampil sebagai identitas
        // akun terkini sesuai kontrak M09 Final Acceptance.
        $this->assertStringContainsString(self::ALPHABETIC_CREDENTIAL, $listEncoded);
        $this->assertStringNotContainsString('Synthetic-Embedded-9z!', $listEncoded);
        $this->assertStringNotContainsString('Nama Lama Aman', $listEncoded);
        $this->assertStringContainsString('Admin Riwayat', $listEncoded);
        $userOptionsByValue = [];
        foreach ($listProps['filterOptions']['users'] as $option) {
            $userOptionsByValue[(string) $option['value']] = $option;
        }
        $this->assertArrayHasKey((string) $this->admin->id, $userOptionsByValue);
        $this->assertSame('Admin Riwayat · Admin', $userOptionsByValue[(string) $this->admin->id]['title']);
        $this->assertSame(self::ALPHABETIC_CREDENTIAL.' · Operator', $userOptionsByValue[(string) $unsafeOptionUser->id]['title']);
    }

    /**
     * Kontrak identitas sesudah konsolidasi: kind aktor selalu ada,
     * current_account hanya bila relasi User memang ada pada batch,
     * dan nama akun existing dipakai sebagai identitas terkini, bukan
     * snapshot historis. Login gagal anonim tidak pernah dilabeli Tamu.
     */
    public function test_actor_identity_kind_and_anonymous_failed_login_label(): void
    {
        $unsafeNamedUser = User::forceCreate([
            'name' => self::ALPHABETIC_CREDENTIAL,
            'username' => 'pengguna.identitas.tidak.aman',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
        $userRow = $this->logRow(['user_id' => $unsafeNamedUser->id, 'actor_name_snapshot' => self::ALPHABETIC_CREDENTIAL]);
        $deletedActorRow = $this->logRow(['user_id' => null, 'actor_type' => 'user']);
        $anonymousRow = $this->logRow([
            'module_name' => 'auth',
            'action' => 'login_failed',
            'actor_type' => 'guest',
            'user_id' => null,
            'guest_session_id' => null,
            'actor_name_snapshot' => null,
        ]);
        $guestRow = $this->logRow([
            'module_name' => 'auth',
            'action' => 'login',
            'actor_type' => 'guest',
            'user_id' => null,
            'actor_name_snapshot' => 'Tamu QR',
        ]);

        $userDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$userRow->id)->assertOk()->json();
        $this->assertSame('current_account', $userDetail['actor']['identity_kind']);
        $this->assertSame(self::ALPHABETIC_CREDENTIAL, $userDetail['actor']['name']);
        $this->assertSame('Operator', $userDetail['actor']['role_label']);
        $this->assertArrayHasKey('affected', $userDetail);
        $this->assertNull($userDetail['affected']);

        $deletedDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$deletedActorRow->id)->assertOk()->json();
        $this->assertSame('deleted_account', $deletedDetail['actor']['identity_kind']);
        $this->assertSame('Pengguna Terhapus', $deletedDetail['actor']['name']);

        $anonymousDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$anonymousRow->id)->assertOk()->json();
        $this->assertSame('Pengguna belum terautentikasi', $anonymousDetail['actor']['name']);
        $this->assertSame('unauthenticated', $anonymousDetail['actor']['identity_kind']);
        $this->assertNotSame('Tamu', $anonymousDetail['actor']['name']);

        $guestDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$guestRow->id)->assertOk()->json();
        $this->assertSame('Tamu', $guestDetail['actor']['name']);
        $this->assertSame('guest', $guestDetail['actor']['identity_kind']);

        // user_id fiktif melanggar FK user_activity_logs_user_id_foreign;
        // akun sungguhan dihapus lewat forceDelete (nullOnDelete) sehingga
        // user_id menjadi null dan presenter memasangkan label terhapus
        // dengan kind deleted_account, tanpa snapshot historis.
        $formerActor = User::query()->forceCreate([
            'name' => 'Pengguna Dulu',
            'username' => 'pengguna.dulu',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
        $formerRow = $this->logRow(['user_id' => $formerActor->id, 'actor_name_snapshot' => 'Pengguna Dulu']);
        $formerActor->forceDelete();
        $this->assertNull($formerRow->fresh()->user_id);
        $formerDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$formerRow->id)->assertOk()->json();
        $this->assertSame('deleted_account', $formerDetail['actor']['identity_kind']);
        $this->assertSame('Pengguna Terhapus', $formerDetail['actor']['name']);
        $this->assertStringNotContainsString('Pengguna Dulu', json_encode($formerDetail));

        // Jalur list memakai batch yang sama: kind dan name identik. Nama
        // akun existing sintetis huntertwo tampil sebagai identitas
        // terkini; yang tetap dilarang keluar adalah credential historis
        // pada metadata, yang sudah dibuktikan detail di atas.
        $wibToday = now('Asia/Jakarta')->toDateString();
        $list = $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?period=custom&date_from='.$wibToday.'&date_to='.$wibToday);
        $listProps = $list->viewData('page')['props'];
        $listEncoded = json_encode($listProps);
        $this->assertStringContainsString(self::ALPHABETIC_CREDENTIAL, $listEncoded);
        $rowsById = [];
        foreach ($listProps['activities']['data'] as $row) {
            $rowsById[$row['id']] = $row;
            $this->assertArrayHasKey('affected', $row);
            $this->assertArrayHasKey('identity_kind', $row['actor']);
        }
        $this->assertSame('current_account', $rowsById[$userRow->id]['actor']['identity_kind']);
        $this->assertSame('unauthenticated', $rowsById[$anonymousRow->id]['actor']['identity_kind']);
        $this->assertSame('deleted_account', $rowsById[$deletedActorRow->id]['actor']['identity_kind']);
    }

    /**
     * Nama akun existing yang tidak dapat ditampilkan secara aman jatuh ke
     * label numerik. Karakter kontrol pada nama dan role di luar allowlist
     * tidak pernah diteruskan; identity_kind tetap current_account karena
     * akunnya memang ada pada batch.
     */
    public function test_current_account_identity_falls_back_for_control_characters_and_unknown_role(): void
    {
        $unsafeUser = User::forceCreate([
            'name' => "Nama\x07Tidak Aman",
            'username' => 'pengguna.identitas.kontrol',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
        $unsafeRow = $this->logRow(['user_id' => $unsafeUser->id]);
        $unsafeDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$unsafeRow->id)->assertOk()->json();
        $this->assertSame('Pengguna #'.$unsafeUser->id, $unsafeDetail['actor']['name']);
        $this->assertNull($unsafeDetail['actor']['role_label']);
        $this->assertSame('current_account', $unsafeDetail['actor']['identity_kind']);
        $this->assertStringNotContainsString('Tidak Aman', json_encode($unsafeDetail));

        // Skema users menolak role di luar allowlist pada level database,
        // jadi cabang presenter untuk role asing dibuktikan langsung
        // dengan model non-persisten dan batch yang melewatinya.
        $unknownRoleUser = new User([
            'name' => 'Nama Role Asing',
            'role' => 'superadmin',
        ]);
        $unknownRoleUser->forceFill(['id' => $unsafeUser->id + 1000]);
        $unknownRoleLog = new UserActivityLog([
            'actor_type' => 'user',
            'user_id' => $unknownRoleUser->id,
            'module_name' => 'auth',
            'action' => 'login',
        ]);
        $unknownRoleLog->forceFill(['id' => 999001]);
        $unknownRoleSummary = app(ActivityLogPresenter::class)->summary(
            $unknownRoleLog,
            [$unknownRoleUser->id => $unknownRoleUser],
        );
        $this->assertSame('Nama Role Asing', $unknownRoleSummary['actor']['name']);
        $this->assertNull($unknownRoleSummary['actor']['role_label']);
        $this->assertSame('current_account', $unknownRoleSummary['actor']['identity_kind']);
        $this->assertStringNotContainsString('superadmin', json_encode($unknownRoleSummary));
    }

    /**
     * Pengguna terdampak terpisah dari aktor: hanya pasangan user yang
     * dikenal dengan table_name `users` literal dan record_id positif
     * yang boleh menyelesaikan objek melalui model User yang diizinkan.
     * Log spoofable dan tabel lain tidak pernah memicu resolusi.
     */
    public function test_affected_user_projection_requires_known_event_and_users_table(): void
    {
        $target = User::query()->create([
            'name' => self::ALPHABETIC_CREDENTIAL,
            'username' => 'pengguna.terdampak',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $deactivateRow = $this->logRow([
            'module_name' => 'pengaturan_user',
            'action' => 'deactivate',
            'table_name' => 'users',
            'record_id' => $target->id,
            'old_values' => ['is_active' => true],
            'new_values' => ['is_active' => false],
        ]);

        // Baris hasil fetch database langsung (bukan model in-memory):
        // record_id tanpa cast int dapat datang sebagai string digit dan
        // tetap harus menyelesaikan objek yang sama.
        $freshRow = $deactivateRow->fresh();
        $this->assertNotNull($freshRow);
        $presenter = app(ActivityLogPresenter::class);
        $freshBatch = User::query()->whereIn('id', ActivityLogPresenter::collectUserIds([$freshRow]))->get(['id'])->keyBy(fn (User $user): int => (int) $user->id)->all();
        $freshAffected = $presenter->affectedProjection($freshRow, $freshBatch);
        $this->assertSame($target->id, $freshAffected['id']);
        $this->assertSame('current_account', $freshAffected['identity_kind']);

        $detail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$deactivateRow->id)->assertOk()->json();
        $this->assertSame('Menonaktifkan Akun', $detail['action']['label']);
        $this->assertSame('Admin Riwayat', $detail['actor']['name']);
        $this->assertSame('Admin', $detail['actor']['role_label']);
        $this->assertSame('current_account', $detail['actor']['identity_kind']);
        $this->assertSame([
            'type' => 'user',
            'id' => $target->id,
            'name' => self::ALPHABETIC_CREDENTIAL,
            'role_label' => 'Operator',
            'identity_kind' => 'current_account',
        ], $detail['affected']);

        $changesByField = [];
        foreach ($detail['changes'] as $change) {
            $changesByField[$change['field']] = $change;
            $this->assertNotSame('is_active', $change['label']);
            $this->assertNotSame('name', $change['label']);
        }
        $this->assertSame('Status akun', $changesByField['is_active']['label']);

        // Normalisasi trim/lower hanya untuk perbandingan literal `users`.
        $upperRow = $this->logRow([
            'module_name' => 'ai_manager',
            'action' => 'grant',
            'table_name' => ' Users ',
            'record_id' => $target->id,
        ]);
        $upperDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$upperRow->id)->assertOk()->json();
        $this->assertSame($target->id, $upperDetail['affected']['id']);
        $this->assertSame('Memberikan Hak Kelola AI', $upperDetail['action']['label']);

        $deletedTargetId = 999998;
        $deletedRow = $this->logRow([
            'module_name' => 'pengaturan_user',
            'action' => 'delete',
            'table_name' => 'users',
            'record_id' => $deletedTargetId,
        ]);
        $deletedDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$deletedRow->id)->assertOk()->json();
        $this->assertSame([
            'type' => 'user',
            'id' => $deletedTargetId,
            'name' => 'Pengguna #'.$deletedTargetId,
            'role_label' => null,
            'identity_kind' => 'deleted_account',
        ], $deletedDetail['affected']);

        $spoofRows = [
            $this->logRow(['module_name' => 'auth', 'action' => 'login', 'table_name' => 'users', 'record_id' => $target->id]),
            $this->logRow(['module_name' => 'pengaturan_user', 'action' => 'bootstrap', 'table_name' => 'users', 'record_id' => $target->id]),
            $this->logRow(['module_name' => 'pengaturan_user', 'action' => 'update', 'table_name' => 'guest_sessions', 'record_id' => $target->id]),
            $this->logRow(['module_name' => 'pengaturan_user', 'action' => 'update', 'table_name' => 'users', 'record_id' => 0]),
            $this->logRow(['module_name' => 'pengaturan_user', 'action' => 'update', 'table_name' => 'users', 'record_id' => null]),
            $this->logRow(['module_name' => 'kode_asing', 'action' => 'update', 'table_name' => 'users', 'record_id' => $target->id]),
        ];
        foreach ($spoofRows as $spoofRow) {
            $spoofDetail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$spoofRow->id)->assertOk()->json();
            $this->assertNull($spoofDetail['affected'], 'Log '.$spoofRow->id.' tidak boleh menyelesaikan pengguna terdampak.');
            $this->assertArrayHasKey('affected', $spoofDetail);
        }

        // Presenter langsung juga menolak record_id non-integer dan
        // table_name bukan literal users tanpa lookup dinamis apa pun.
        $directLog = new UserActivityLog([
            'module_name' => 'pengaturan_user',
            'action' => 'update',
            'table_name' => 'users',
            'record_id' => 'bukan-id',
        ]);
        $this->assertNull($presenter->affectedProjection($directLog, []));
        $this->assertNull($presenter->affectedProjection(new UserActivityLog([
            'module_name' => 'pengaturan_user',
            'action' => 'update',
            'table_name' => 'guest_sessions',
            'record_id' => $target->id,
        ]), [$target->id => $target]));
        // String digit murni diterima (bentuk fetch tanpa cast), sedangkan
        // overflow dan string arbitrer ditolak tanpa cast bebas.
        $digitStringLog = new UserActivityLog([
            'module_name' => 'pengaturan_user',
            'action' => 'update',
            'table_name' => 'users',
            'record_id' => (string) $target->id,
        ]);
        $this->assertSame($target->id, $presenter->affectedProjection($digitStringLog, [$target->id => $target])['id']);
        $digitStringLog->record_id = '999999999999999999999999999';
        $this->assertNull($presenter->affectedProjection($digitStringLog, []));
    }

    /**
     * Label bisnis spesifik dan nama field bisnis: tidak ada label
     * generik pasif untuk event user/master yang dikenal, dan nama field
     * teknis tidak pernah menjadi label tampilan.
     */
    public function test_business_activity_and_field_labels_are_specific(): void
    {
        $cases = [
            ['pengaturan_user', 'create', 'Membuat Akun'],
            ['pengaturan_user', 'update', 'Mengubah Akun', ['role' => 'Role', 'is_active' => 'Status akun']],
            ['pengaturan_user', 'activate', 'Mengaktifkan Akun'],
            ['pengaturan_user', 'deactivate', 'Menonaktifkan Akun'],
            ['pengaturan_user', 'delete', 'Menghapus Akun'],
            ['pengaturan_user', 'reset_password', 'Mengatur Ulang Password'],
            ['ai_manager', 'grant', 'Memberikan Hak Kelola AI'],
            ['ai_manager', 'revoke', 'Mencabut Hak Kelola AI'],
            ['ai_manager', 'recovery_grant', 'Memulihkan Hak Kelola AI'],
            ['master_action', 'create', 'Membuat Action'],
            ['master_action', 'update', 'Mengubah Action'],
            ['master_action_preset', 'update', 'Mengubah Preset Action'],
            ['master_checksheet', 'update', 'Mengubah Checksheet'],
            ['master_lokasi', 'create', 'Membuat Lokasi'],
            ['master_mesin', 'update', 'Mengubah Mesin'],
        ];

        // Kasus tanpa field bisnis memakai tuple tiga elemen; field keempat
        // hanya ada pada kasus yang benar-benar menguji label field.
        foreach ($cases as $case) {
            [$module, $action, $expectedLabel] = $case;
            $expectedFields = $case[3] ?? [];
            $row = $this->logRow([
                'module_name' => $module,
                'action' => $action,
                'new_values' => $expectedFields ?? [],
            ]);
            $detail = $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$row->id)->assertOk()->json();
            $this->assertSame($expectedLabel, $detail['action']['label'], $module.'/'.$action);
            foreach ($expectedFields ?? [] as $field => $expectedFieldLabel) {
                $change = collect($detail['changes'])->firstWhere('field', $field);
                $this->assertNotNull($change, $module.'/'.$action.' field '.$field);
                $this->assertSame($expectedFieldLabel, $change['label']);
            }
        }
    }

    /**
     * Batch identitas tidak menimbulkan N+1: jumlah query tabel users
     * untuk halaman penuh yang seluruh barisnya aktor user tetap satu
     * query whereIn batch, bukan satu query per baris.
     */
    public function test_identity_batch_does_not_query_per_row(): void
    {
        $otherUsers = [];
        for ($index = 0; $index < 5; $index++) {
            $otherUsers[] = User::query()->create([
                'name' => 'Pengguna Batch '.$index,
                'username' => 'pengguna.batch.'.$index,
                'password' => Hash::make('password'),
                'role' => 'operator',
                'is_active' => true,
            ]);
        }

        $logs = [];
        foreach ($otherUsers as $otherUser) {
            $logs[] = $this->logRow([
                'user_id' => $otherUser->id,
                'module_name' => 'pengaturan_user',
                'action' => 'update',
                'table_name' => 'users',
                'record_id' => $otherUser->id,
            ]);
        }

        $countUsersQueries = function (array $queries): int {
            $count = 0;
            foreach ($queries as $query) {
                if (is_array($query) && str_contains((string) ($query['query'] ?? ''), '"users"')) {
                    $count++;
                }
            }

            return $count;
        };

        $today = now('Asia/Jakarta')->toDateString();
        $url = '/settings/activity-logs?period=custom&date_from='.$today.'&date_to='.$today;

        DB::enableQueryLog();
        $this->actingAsPrime($this->admin)->get($url)->assertOk();
        $firstCount = $countUsersQueries(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        foreach ($otherUsers as $otherUser) {
            $this->logRow([
                'user_id' => $otherUser->id,
                'module_name' => 'pengaturan_user',
                'action' => 'update',
                'table_name' => 'users',
                'record_id' => $otherUser->id,
            ]);
        }

        DB::enableQueryLog();
        $this->actingAsPrime($this->admin)->get($url)->assertOk();
        $secondCount = $countUsersQueries(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        $this->assertSame($firstCount, $secondCount);
        $this->assertLessThanOrEqual(3, $firstCount);
        $this->assertTrue(Schema::hasTable('users'));
    }

    public function test_report_export_events_have_specific_labels_but_unknown_outcome(): void
    {
        $pmPdf = $this->logRow(['module_name' => 'report_pm', 'action' => 'export_pdf']);
        $pmExcel = $this->logRow(['module_name' => 'report_pm', 'action' => 'export_excel']);
        $breakdownPdf = $this->logRow(['module_name' => 'report_breakdown', 'action' => 'export_pdf']);
        $breakdownExcel = $this->logRow(['module_name' => 'report_breakdown', 'action' => 'export_excel']);

        foreach ([$pmPdf, $pmExcel, $breakdownPdf, $breakdownExcel] as $log) {
            $detail = $this->actingAsPrime($this->admin)
                ->getJson('/settings/activity-logs/'.$log->id)
                ->assertOk()
                ->json();
            $this->assertSame('unknown', $detail['outcome']);
            $this->assertSame($log->action, $detail['action']['code']);
            $this->assertStringContainsString('Ekspor', $detail['action']['label']);
        }

        $this->assertSame(
            'Ekspor PDF Laporan PM',
            $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$pmPdf->id)->json()['action']['label']
        );
        $this->assertSame(
            'Ekspor Excel Laporan PM',
            $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$pmExcel->id)->json()['action']['label']
        );
        $this->assertSame(
            'Ekspor PDF Laporan Breakdown',
            $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$breakdownPdf->id)->json()['action']['label']
        );
        $this->assertSame(
            'Ekspor Excel Laporan Breakdown',
            $this->actingAsPrime($this->admin)->getJson('/settings/activity-logs/'.$breakdownExcel->id)->json()['action']['label']
        );

        $base = '/settings/activity-logs?period=custom&date_from='.now()->toDateString().'&date_to='.now()->toDateString();
        $this->actingAsPrime($this->admin)->get($base.'&search='.urlencode('Ekspor Excel Laporan PM'))
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 1));
        $this->actingAsPrime($this->admin)->get($base.'&search='.urlencode('Ekspor PDF Laporan Breakdown'))
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 1));
    }

    /**
     * Batas periode mengikuti kalender WIB: timestamp tersimpan
     * 2026-12-14 18:00:00 adalah 2026-12-15 01:00 WIB, sehingga masuk
     * periode 15 Desember dan bukan 14 Desember. Pergantian tahun juga
     * dibuktikan pada batas akhir Desember.
     */
    public function test_period_boundaries_follow_wib_calendar_including_year_rollover(): void
    {
        config(['app.timezone' => 'UTC']);
        Carbon::setTestNow('2026-12-15 12:00:00');

        // 2026-12-14 16:59:59 WIB = 23:59:59 pada 14 Desember WIB.
        $previousDay = $this->logRow(['created_at' => '2026-12-14 16:59:59']);
        // 2026-12-15 00:00:00 WIB = tepat pergantian hari WIB.
        $firstMoment = $this->logRow(['created_at' => '2026-12-14 17:00:00']);
        // Contoh acceptance: 2026-12-14T18:00Z = 15 Desember 01:00 WIB.
        $acceptance = $this->logRow(['created_at' => '2026-12-14 18:00:00']);
        // 2026-12-31 23:59:59 WIB masih tahun 2026.
        $yearEnd = $this->logRow(['created_at' => '2026-12-31 16:59:59']);
        // 2027-01-01 00:00:00 WIB sudah tahun berikutnya.
        $nextYear = $this->logRow(['created_at' => '2026-12-31 17:00:00']);

        $dec15 = $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?period=custom&date_from=2026-12-15&date_to=2026-12-15');
        $dec15Ids = array_column($dec15->viewData('page')['props']['activities']['data'], 'id');
        $this->assertContains($acceptance->id, $dec15Ids);
        $this->assertContains($firstMoment->id, $dec15Ids);
        $this->assertNotContains($previousDay->id, $dec15Ids);

        $summaryById = [];
        foreach ($dec15->viewData('page')['props']['activities']['data'] as $summary) {
            $summaryById[$summary['id']] = $summary;
        }
        // Serialisasi harus menyatakan instant yang sama dengan instant
        // tersimpan (bukan dinding WIB yang ditulis ulang sebagai UTC).
        $this->assertTrue(Carbon::parse($summaryById[$acceptance->id]['occurred_at'])
            ->equalTo(Carbon::parse('2026-12-14T18:00:00Z')));
        $this->assertTrue(Carbon::parse($summaryById[$firstMoment->id]['occurred_at'])
            ->equalTo(Carbon::parse('2026-12-14T17:00:00Z')));
        $this->assertStringEndsWith('+00:00', $summaryById[$acceptance->id]['occurred_at']);

        $dec14 = $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?period=custom&date_from=2026-12-14&date_to=2026-12-14');
        $dec14Ids = array_column($dec14->viewData('page')['props']['activities']['data'], 'id');
        $this->assertContains($previousDay->id, $dec14Ids);
        $this->assertNotContains($acceptance->id, $dec14Ids);

        $dec31 = $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?period=custom&date_from=2026-12-31&date_to=2026-12-31');
        $dec31Ids = array_column($dec31->viewData('page')['props']['activities']['data'], 'id');
        $this->assertContains($yearEnd->id, $dec31Ids);
        $this->assertNotContains($nextYear->id, $dec31Ids);
    }

    /**
     * Prop manageAi dan activityTimeZone mengikuti kontrak beku:
     * manageAi hanya true bagi Admin pemilik permission existing,
     * sedangkan activityTimeZone selalu Asia/Jakarta.
     */
    public function test_list_props_expose_manage_ai_permission_and_wib_timezone(): void
    {
        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('manageAi', false)
                ->where('activityTimeZone', 'Asia/Jakarta'),
            );

        // manage_ai bukan fillable, jadi fixture wajib melalui factory
        // seperti pola test AI existing.
        $aiAdmin = User::factory()->create([
            'name' => 'Admin AI Riwayat',
            'username' => 'admin.ai.riwayat',
            'role' => 'admin',
            'is_active' => true,
            'manage_ai' => true,
        ]);

        $this->actingAsPrime($aiAdmin)
            ->get('/settings/activity-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('manageAi', true)
                ->where('activityTimeZone', 'Asia/Jakarta'),
            );
    }

    public function test_unauthenticated_is_redirected_to_login(): void
    {
        $this->get('/settings/activity-logs')->assertRedirect('/login');
        $this->getJson('/settings/activity-logs/1')->assertUnauthorized();
    }

    public function test_detail_missing_record_is_generic_404_without_data(): void
    {
        $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/999999')
            ->assertNotFound()
            ->assertJsonMissingPath('data')
            ->assertJsonPath('message', 'Aktivitas tidak ditemukan.');
    }

    public function test_default_today_uses_wib_half_open_range(): void
    {
        // Timezone aplikasi sengaja berbeda dari Asia/Jakarta untuk
        // membuktikan batas hari mengikuti kalender WIB, bukan aplikasi.
        config(['app.timezone' => 'America/New_York']);
        // 2026-12-14 04:30 UTC == 2026-12-14 11:30 WIB (hari WIB 14).
        Carbon::setTestNow('2026-12-14 04:30:00');

        // 2026-12-14 04:30:00 dinding aplikasi == 2026-12-14 11:30 WIB
        // pada fixture yang ditulis apa adanya pada test terisolasi.
        $this->logRow(['created_at' => Carbon::parse('2026-12-14 11:30:00', 'Asia/Jakarta')->setTimezone('America/New_York')->format('Y-m-d H:i:s')]);
        // 2026-12-13 WIB, tidak boleh ikut default today WIB.
        $this->logRow(['created_at' => Carbon::parse('2026-12-13 11:30:00', 'Asia/Jakarta')->setTimezone('America/New_York')->format('Y-m-d H:i:s')]);

        $response = $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs');

        $response->assertOk();
        $this->assertSame('2026-12-14', $response->viewData('page')['props']['filters']['date_from']);
        $summary = $response->viewData('page')['props']['activities']['data'];
        $this->assertCount(1, $summary);
    }

    public function test_custom_date_range_is_validated_and_half_open(): void
    {
        config(['app.timezone' => 'UTC']);
        Carbon::setTestNow('2026-12-15 12:00:00');

        // Fixture ditulis sebagai string dinding UTC aplikasi; batas WIB
        // 2026-12-10..2026-12-12 berarti [2026-12-09 17:00Z, 2026-12-12 17:00Z).
        $this->logRow(['created_at' => '2026-12-09 17:00:00']);
        $this->logRow(['created_at' => '2026-12-12 16:59:59']);
        $this->logRow(['created_at' => '2026-12-12 17:00:00']);

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?period=custom&date_from=2026-12-10&date_to=2026-12-12')
            ->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('activities.total', 2)
                ->where('filters.date_from', '2026-12-10')
                ->where('filters.date_to', '2026-12-12'),
            );

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?period=custom&date_from=2026-12-12&date_to=2026-12-10')
            ->assertSessionHasErrors('date_to');
    }

    public function test_user_filter_deleted_excludes_guest_and_system(): void
    {
        $this->logRow(['user_id' => null, 'actor_type' => 'user', 'actor_name_snapshot' => 'Mantan Admin']);
        $this->logRow(['user_id' => null, 'actor_type' => 'guest', 'actor_name_snapshot' => 'Tamu QR']);
        $this->logRow(['user_id' => null, 'actor_type' => 'system', 'actor_name_snapshot' => null]);
        $this->logRow(['user_id' => $this->admin->id]);

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?user_id=deleted')
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('activities.total', 1),
            );

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?user_id=guest')
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('activities.total', 1),
            );

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?user_id=system')
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('activities.total', 1),
            );
    }

    public function test_user_filter_existing_user_only_matches_that_actor(): void
    {
        $this->logRow(['user_id' => $this->admin->id]);
        $this->logRow(['user_id' => $this->operator->id, 'actor_name_snapshot' => 'Operator Riwayat']);

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?user_id='.$this->operator->id)
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('activities.total', 1),
            );
    }

    public function test_historical_actor_snapshot_survives_rename_and_account_deletion(): void
    {
        $actor = User::query()->create([
            'name' => 'Nama Akun Lama',
            'username' => 'akun.snapshot',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $log = $this->logRow([
            'user_id' => $actor->id,
            'actor_name_snapshot' => 'Nama Akun Lama',
        ]);

        $assertCurrentAccountIdentity = function (string $expectedName) use ($actor, $log): void {
            $row = $this->actingAsPrime($this->admin)
                ->getJson('/settings/activity-logs/'.$log->id)
                ->assertOk()
                ->json();

            $this->assertSame('user', $row['actor']['type']);
            // Snapshot historis tidak diteruskan. Selama akun existing,
            // nama terkini akun dipakai apa adanya setelah normalisasi;
            // setelah akun dihapus user_id menjadi null dan label berubah
            // menjadi terhapus tanpa memakai snapshot lama.
            $this->assertSame($expectedName, $row['actor']['name']);
            $this->assertSame('Operator', $row['actor']['role_label']);
            $this->assertSame('current_account', $row['actor']['identity_kind']);
            if ($expectedName !== 'Nama Akun Lama') {
                $this->assertStringNotContainsString('Nama Akun Lama', json_encode($row));
            }

            $wibToday = now('Asia/Jakarta')->toDateString();
            $list = $this->actingAsPrime($this->admin)
                ->get('/settings/activity-logs?user_id='.$actor->id.'&period=custom&date_from='.$wibToday.'&date_to='.$wibToday);
            $listRows = $list->viewData('page')['props']['activities']['data'];
            $this->assertCount(1, $listRows);
            $this->assertSame($expectedName, $listRows[0]['actor']['name']);
            $this->assertSame('Operator', $listRows[0]['actor']['role_label']);
        };

        $assertCurrentAccountIdentity('Nama Akun Lama');

        $actor->forceFill(['name' => '  Nama Akun Baru  '])->save();
        $assertCurrentAccountIdentity('Nama Akun Baru');

        $actor->forceDelete();
        $this->assertNull(User::query()->find($actor->id));
        $this->assertNull($log->fresh()->user_id);
        $this->assertSame('Nama Akun Lama', $log->fresh()->actor_name_snapshot);

        $detail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$log->id)
            ->assertOk()
            ->json();
        $this->assertSame('user', $detail['actor']['type']);
        $this->assertSame('Pengguna Terhapus', $detail['actor']['name']);
        $this->assertNull($detail['actor']['role_label']);
        $this->assertSame('deleted_account', $detail['actor']['identity_kind']);
        $this->assertStringNotContainsString('Nama Akun Baru', json_encode($detail));

        $this->actingAsPrime($this->admin)
            ->get('/settings/activity-logs?user_id=deleted')
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('activities.total', 1)
                ->where('activities.data.0.actor.name', 'Pengguna Terhapus')
                ->where('activities.data.0.actor.type', 'user'),
            );
    }

    public function test_outcome_mapping_covers_fixed_pairs_and_connection_test_states(): void
    {
        Carbon::setTestNow('2026-12-14 12:00:00');
        config(['app.timezone' => 'UTC']);

        $this->logRow(['module_name' => 'auth', 'action' => 'login']);
        $this->logRow(['module_name' => 'auth', 'action' => 'login_failed']);
        $this->logRow(['module_name' => 'authorization', 'action' => 'access_denied']);
        $this->logRow(['module_name' => 'machine', 'action' => 'machine_not_found']);
        $this->logRow(['module_name' => 'machine', 'action' => 'scan_qr']);
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => ['final_state' => 'passed']]);
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => ['final_state' => 'failed']]);
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => ['final_state' => 'superseded']]);
        $this->logRow(['module_name' => 'report_pm', 'action' => 'export_pdf']);
        $this->logRow(['module_name' => 'kode_asing_'.self::SECRET, 'action' => 'aksi_'.self::SECRET]);

        $base = '/settings/activity-logs?period=custom&date_from='.now()->toDateString().'&date_to='.now()->toDateString();

        // Fixture sukses hanya tiga: auth/login, machine/scan_qr, dan
        // connection_test dengan final_state passed.
        $this->actingAsPrime($this->admin)->get($base.'&outcome=success')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 3));

        $this->actingAsPrime($this->admin)->get($base.'&outcome=failed')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 3));

        $this->actingAsPrime($this->admin)->get($base.'&outcome=denied')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 1));

        $this->actingAsPrime($this->admin)->get($base.'&outcome=unknown')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 3));
    }

    public function test_unknown_outcome_includes_connection_test_with_missing_final_state(): void
    {
        Carbon::setTestNow('2026-12-14 12:00:00');
        config(['app.timezone' => 'UTC']);

        // final_state null, kunci tidak ada, dan new_values kosong seluruhnya:
        // outcome() memproyeksikan ketiganya sebagai unknown, sehingga filter
        // unknown wajib menyertakannya juga (paritas proyeksi vs query pada
        // logika tiga-nilai SQL; NULL JSON tidak boleh hilang).
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => ['final_state' => null]]);
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => ['other' => 'value']]);
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => null]);
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => ['final_state' => 'passed']]);
        $this->logRow(['module_name' => 'auth', 'action' => 'login']);

        $base = '/settings/activity-logs?period=custom&date_from='.now()->toDateString().'&date_to='.now()->toDateString();

        $unknown = $this->actingAsPrime($this->admin)->get($base.'&outcome=unknown');
        $unknown->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 3));
        $unknownRows = $unknown->viewData('page')['props']['activities']['data'];
        $this->assertSame(
            ['unknown', 'unknown', 'unknown'],
            array_column($unknownRows, 'outcome')
        );

        // Paritas partisi: baris dengan final_state null/hilang tidak boleh
        // bocor ke outcome lain mana pun; success hanya berisi dua baris
        // eksplisit (connection_test passed dan auth/login).
        $this->actingAsPrime($this->admin)->get($base.'&outcome=success')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 2));

        $this->actingAsPrime($this->admin)->get($base.'&outcome=failed')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 0));

        $this->actingAsPrime($this->admin)->get($base.'&outcome=denied')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 0));
    }

    public function test_search_matches_only_defined_labels_not_historical_secrets(): void
    {
        $this->logRow([
            'module_name' => 'auth',
            'action' => 'login',
            'description' => 'rahasia historis '.self::SECRET,
            'new_values' => ['name' => self::SECRET],
        ]);
        $this->logRow(['module_name' => 'master_mesin', 'action' => 'create']);

        $base = '/settings/activity-logs?period=custom&date_from='.now()->toDateString().'&date_to='.now()->toDateString();

        // Label modul cocok; secret historis tidak pernah menjadi jalur cari.
        $this->actingAsPrime($this->admin)->get($base.'&search=Autentikasi')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 1));

        $this->actingAsPrime($this->admin)->get($base.'&search='.self::SECRET)
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 0));
    }

    public function test_search_by_outcome_label_includes_all_rows_of_that_outcome(): void
    {
        Carbon::setTestNow('2026-12-14 12:00:00');
        config(['app.timezone' => 'UTC']);

        // Tiga baris failed dari producer berbeda; label aksi login_failed
        // ("Masuk Gagal") juga cocok kata "gagal", tetapi pencarian label
        // outcome wajib tetap menyertakan dua baris failed lainnya.
        $this->logRow(['module_name' => 'auth', 'action' => 'login_failed']);
        $this->logRow(['module_name' => 'machine', 'action' => 'machine_not_found']);
        $this->logRow(['module_name' => 'ai_provider_configuration', 'action' => 'connection_test', 'new_values' => ['final_state' => 'failed']]);
        $this->logRow(['module_name' => 'auth', 'action' => 'login']);

        $base = '/settings/activity-logs?period=custom&date_from='.now()->toDateString().'&date_to='.now()->toDateString();

        $this->actingAsPrime($this->admin)->get($base.'&search=Gagal')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 3));

        $this->actingAsPrime($this->admin)->get($base.'&search=Berhasil')
            ->assertInertia(fn (Assert $page): Assert => $page->where('activities.total', 1));
    }

    public function test_pagination_is_25_with_stable_id_desc_order_on_equal_timestamps(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->logRow();
        }

        $page1 = $this->actingAsPrime($this->admin)->get('/settings/activity-logs');
        $data1 = $page1->viewData('page')['props']['activities']['data'];
        $this->assertCount(25, $data1);
        $ids1 = array_column($data1, 'id');
        $sorted = $ids1;
        rsort($sorted);
        $this->assertSame($sorted, $ids1);

        $page2 = $this->actingAsPrime($this->admin)->get('/settings/activity-logs?page=2');
        $data2 = $page2->viewData('page')['props']['activities']['data'];
        $this->assertCount(1, $data2);
    }

    public function test_list_and_detail_never_echo_historical_secrets_or_raw_codes(): void
    {
        $log = $this->logRow([
            'module_name' => 'kode_asli_'.self::SECRET,
            'action' => 'aksi_asli_'.self::SECRET,
            'actor_name_snapshot' => 'password=rahasia',
            'description' => 'token '.self::SECRET.' https://user:pass@example.test/x?api_key=rahasia',
            'ip_address' => '203.0.113.10',
            'user_agent' => 'Agent Rahasia',
            'guest_session_id' => null,
            'old_values' => [
                'name' => 'Nama Lama',
                'machine_code' => 'MCH-001',
                'api_key' => self::SECRET,
                'nested' => ['password' => self::SECRET],
            ],
            'new_values' => [
                'name' => self::SECRET,
                'machine_code' => 'MCH-002',
                'qr_code_path' => 'qr-codes/MCH-002.svg',
                'version' => '2.0',
            ],
        ]);

        $detail = $this->actingAsPrime($this->admin)
            ->getJson('/settings/activity-logs/'.$log->id)
            ->assertOk()
            ->json();

        $encoded = json_encode($detail);
        $this->assertStringNotContainsString(self::SECRET, $encoded);
        $this->assertStringNotContainsString('203.0.113.10', $encoded);
        $this->assertStringNotContainsString('Agent Rahasia', $encoded);
        $this->assertStringNotContainsString('kode_asli', $encoded);
        $this->assertStringNotContainsString('aksi_asli', $encoded);
        $this->assertArrayNotHasKey('ip_address', $detail);
        $this->assertArrayNotHasKey('guest_session_id', $detail);
        $this->assertArrayNotHasKey('user_agent', $detail);

        $fields = array_column($detail['changes'], 'field');
        $this->assertContains('machine_code', $fields);
        // Field teks bebas tetap tampil sebagai perubahan yang
        // disembunyikan; field sensitif di luar allowlist tidak tampil.
        $this->assertContains('name', $fields);
        $this->assertNotContains('api_key', $fields);
        $changesByField = [];
        foreach ($detail['changes'] as $change) {
            $changesByField[$change['field']] = $change;
        }
        $this->assertSame('Disembunyikan', $changesByField['name']['before']);
        $this->assertSame('Disembunyikan', $changesByField['name']['after']);
        // Kode bisnis teks tidak dapat dibuktikan aman dari bentuknya,
        // termasuk pada record asing: seluruh nilai string tersebut
        // disembunyikan tanpa membuka kode mentah.
        $this->assertSame('Disembunyikan', $changesByField['machine_code']['after']);
        $this->assertSame('Disembunyikan', $changesByField['version']['after']);
        $this->assertSame('Disembunyikan', $changesByField['qr_code_path']['after']);

        $list = $this->actingAsPrime($this->admin)->get('/settings/activity-logs');
        $listEncoded = json_encode($list->viewData('page')['props']['activities']['data']);
        $this->assertStringNotContainsString(self::SECRET, $listEncoded);
        $this->assertStringNotContainsString('kode_asli', $listEncoded);
    }

    public function test_failed_login_records_one_anonymous_row_and_preserves_response(): void
    {
        $this->from('/login')->post('/login', [
            'username' => 'admin.riwayat',
            'password' => 'wrong-password-marker',
        ])->assertRedirect('/login')
            ->assertSessionHasErrors('username');

        $rows = UserActivityLog::query()
            ->where('module_name', 'auth')
            ->where('action', 'login_failed')
            ->get();

        $this->assertCount(1, $rows);
        $row = $rows->first();
        // Kontrak anonim eksplisit: actor selalu guest dengan seluruh
        // identifier null, bukan hasil inferensi dari request.
        $this->assertSame('guest', $row->actor_type);
        $this->assertNull($row->user_id);
        $this->assertNull($row->guest_session_id);
        $this->assertNull($row->actor_name_snapshot);
        $this->assertNull($row->table_name);
        $this->assertNull($row->record_id);
        $this->assertNull($row->old_values);
        $this->assertNull($row->new_values);
        $this->assertNull($row->ip_address);
        $this->assertNull($row->user_agent);
        $this->assertSame('Percobaan masuk gagal.', $row->description);

        $encoded = json_encode([$row->toArray(), $row->description, $row->actor_name_snapshot]);
        $this->assertStringNotContainsString('admin.riwayat', $encoded);
        $this->assertStringNotContainsString('wrong-password-marker', $encoded);
    }

    public function test_failed_login_never_persists_user_agent_or_ip(): void
    {
        // User-agent jahat membawa sentinel secret; baris anonim tidak boleh
        // menyimpan user-agent maupun IP sama sekali.
        $sentinel = 'UA-SECRET-'.self::SECRET;

        $this->withHeader('User-Agent', $sentinel)
            ->from('/login')
            ->post('/login', [
                'username' => 'admin.riwayat',
                'password' => 'wrong-password-marker',
            ])
            ->assertRedirect('/login');

        $row = UserActivityLog::query()
            ->where('module_name', 'auth')
            ->where('action', 'login_failed')
            ->firstOrFail();

        $this->assertNull($row->user_agent);
        $this->assertNull($row->ip_address);
        $this->assertStringNotContainsString($sentinel, json_encode($row->toArray()));
    }

    public function test_failed_login_with_active_guest_session_stays_fully_anonymous(): void
    {
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Visitor Rahasia',
            'session_id' => 'guest-session-uji',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ]);

        $this->from('/login')->post('/login', [
            'username' => 'admin.riwayat',
            'password' => 'wrong-password-marker',
        ])->assertRedirect('/login');

        $rows = UserActivityLog::query()
            ->where('module_name', 'auth')
            ->where('action', 'login_failed')
            ->get();

        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('guest', $row->actor_type);
        $this->assertNull($row->user_id);
        $this->assertNull($row->guest_session_id);
        $this->assertNull($row->actor_name_snapshot);

        $encoded = json_encode([$row->toArray(), $row->description, $row->actor_name_snapshot]);
        $this->assertStringNotContainsString('Visitor Rahasia', $encoded);
        $this->assertStringNotContainsString('admin.riwayat', $encoded);
        $this->assertStringNotContainsString('wrong-password-marker', $encoded);
    }

    public function test_successful_login_does_not_record_failed_row(): void
    {
        $this->post('/login', [
            'username' => 'admin.riwayat',
            'password' => 'password',
        ])->assertRedirect();

        $this->assertSame(0, UserActivityLog::query()
            ->where('action', 'login_failed')
            ->count());
    }

    public function test_sop_publication_is_logged_once_after_commit(): void
    {
        $document = $this->readyDocument();
        $publisher = User::factory()->create(['role' => 'admin', 'is_active' => true, 'manage_ai' => true]);
        $this->actingAsPrime($publisher);

        app(KnowledgeDocumentService::class)->publish($document->id, $publisher->id);

        $rows = UserActivityLog::query()
            ->where('module_name', 'knowledge_document_publication')
            ->where('action', 'publish')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame($document->id, $rows->first()->record_id);
    }

    public function test_sop_publication_rollback_writes_no_activity_row(): void
    {
        $document = $this->readyDocument();
        $publisher = User::factory()->create(['role' => 'admin', 'is_active' => true, 'manage_ai' => true]);

        $this->actingAsPrime($publisher);

        try {
            DB::transaction(function () use ($document, $publisher): void {
                app(KnowledgeDocumentService::class)->publish($document->id, $publisher->id);
                throw new \RuntimeException('rollback paksa untuk test');
            });
            $this->fail('Transaksi harus rollback.');
        } catch (\RuntimeException) {
            // Diharapkan: rollback membuang callback afterCommit.
        }

        $this->assertFalse($document->fresh()->is_published);
        $this->assertSame(0, UserActivityLog::query()
            ->where('module_name', 'knowledge_document_publication')
            ->count());
    }

    public function test_pruning_preview_counts_only_strictly_before_cutoff_and_keeps_boundary_and_null(): void
    {
        Carbon::setTestNow('2026-12-14 12:00:00');
        $cutoff = now()->subDays(365);

        $this->logRow(['created_at' => $cutoff->copy()->subSecond()]);
        $this->logRow(['created_at' => $cutoff]);
        $this->logRow(['created_at' => $cutoff->copy()->addSecond()]);
        $this->logRow(['created_at' => null]);

        $preview = (new UserActivityLog)->prunable()->count();
        $this->assertSame(1, $preview);

        Artisan::call('model:prune', [
            '--model' => [UserActivityLog::class],
            '--pretend' => true,
        ]);

        $this->assertSame(4, UserActivityLog::query()->count());
    }

    /**
     * Dokumen READY yang dapat dipublikasikan pada test terisolasi.
     */
    private function readyDocument(): KnowledgeDocument
    {
        $revision = $this->activateEmbeddingRevision();

        return KnowledgeDocument::factory()->create([
            'document_code' => 'FNC-ACT',
            'title' => 'Manual Aktivitas',
            'version' => '1.0',
            'status' => 'ready',
            'vector_space_identity' => 'rag:config-'.$revision->configuration_id.':revision-'.$revision->id.':text-embedding-3-large:3072:cosine',
            'is_published' => false,
        ]);
    }

    private function activateEmbeddingRevision(): AiProviderConfigurationRevision
    {
        $configuration = AiProviderConfiguration::query()->create(['display_name' => 'Embedding', 'purpose' => 'embedding']);
        $revision = new AiProviderConfigurationRevision;
        $revision->forceFill([
            'configuration_id' => $configuration->id,
            'revision_number' => 1,
            'driver' => 'openai-compatible',
            'model_id' => 'text-embedding-3-large',
            'base_url' => 'https://provider.example.test/v1',
            'credential' => 'never-output-this',
            'test_state' => 'passed',
            'test_attempt_id' => 'attempt-1',
            'tested_at' => now(),
            'tested_embedding_dimensions' => 3072,
        ])->save();
        $configuration->forceFill(['active_revision_id' => $revision->id])->save();
        $this->app->instance(AiEndpointPinner::class, new AiEndpointPinner(static fn (string $host): array => ['93.184.216.34']));
        $this->app->instance(VectorStore::class, new ActivityLogTestVectorStore);

        return $revision;
    }
}

/**
 * Fake VectorStore minimal untuk jalur publikasi pada test terisolasi.
 */
final class ActivityLogTestVectorStore implements VectorStore
{
    /** @var array<int, array<string, mixed>> */
    public array $activations = [];

    public function isReady(): bool
    {
        return true;
    }

    public function ensureCollection(VectorSpace $space): void {}

    public function upsert(VectorSpace $space, string $documentId, string $documentVersion, array $chunks, bool $retrievalActive = true): void {}

    public function setRetrievalActive(VectorSpace $space, string $documentId, string $documentVersion, bool $active): void
    {
        $this->activations[] = ['documentId' => $documentId, 'version' => $documentVersion, 'active' => $active];
    }

    public function search(VectorSpace $space, RetrievalQuery $query): array
    {
        return [];
    }

    public function deleteVersion(string $documentId, string $documentVersion): void {}
}
