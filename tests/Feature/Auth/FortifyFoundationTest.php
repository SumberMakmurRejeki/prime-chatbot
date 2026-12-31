<?php

namespace Tests\Feature\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\GuestSession;
use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Kontrak Fortify Assignment A: satu pipeline login akun dengan rate limiting,
 * efek lifecycle tepat satu kali, redirect berbasis role/QR yang aman, serta
 * pemisahan identitas akun dan Tamu yang dipertahankan dari kontrak existing.
 */
class FortifyFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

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
    }

    public function test_operator_cannot_enable_remember_me_via_login_form(): void
    {
        // Parameter remember yang disuntikkan langsung ke POST /login tidak
        // boleh menghasilkan persistent authentication: tidak ada recaller
        // cookie pada response dan remember_token pengguna tidak berubah.
        $rememberTokenBefore = $this->operator->remember_token;

        $response = $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
            'remember' => true,
        ]);

        $response->assertRedirect('/machine-access');
        $this->assertAuthenticatedAs($this->operator);
        $response->assertCookieMissing(auth()->guard('web')->getRecallerName());
        $this->assertTrue($this->operator->fresh()->remember_token === $rememberTokenBefore);
    }

    public function test_operator_cannot_enable_remember_me_via_json_request(): void
    {
        $response = $this->postJson('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
            'remember' => true,
        ]);

        $this->assertAuthenticatedAs($this->operator);
        $response->assertCookieMissing(auth()->guard('web')->getRecallerName());
    }

    public function test_old_password_hash_is_rehashed_on_successful_login(): void
    {
        // phpunit.xml memaksa BCRYPT_ROUNDS=4 untuk kecepatan suite.
        // Fixture legacy ditulis langsung ke kolom database melewati
        // cast hashed (yang menolak konfigurasi berbeda), dengan rounds
        // 5: di atas konfigurasi testing sehingga needsRehash true.
        $legacyHash = Hash::make('password', ['rounds' => 5]);
        DB::table('users')
            ->whereKey($this->operator->id)
            ->update(['password' => $legacyHash]);
        $this->assertTrue(Hash::needsRehash($legacyHash));

        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machine-access');

        $currentHash = (string) $this->operator->fresh()->password;
        $this->assertNotSame($legacyHash, $currentHash);
        $this->assertTrue(Hash::check('password', $currentHash));
        $this->assertFalse(Hash::needsRehash($currentHash));
    }

    public function test_wrong_password_does_not_rehash_password(): void
    {
        $legacyHash = Hash::make('password', ['rounds' => 5]);
        DB::table('users')
            ->where('id', $this->operator->id)
            ->update(['password' => $legacyHash]);

        $this->from('/login')->post('/login', [
            'username' => 'operator.prime',
            'password' => 'kata-sandi-salah',
        ])->assertSessionHasErrors('username');

        $storedRow = DB::table('users')
            ->where('id', $this->operator->id)
            ->first();
        $this->assertSame($legacyHash, (string) ($storedRow->password ?? ''));
    }

    public function test_invalid_account_variants_share_identical_generic_message(): void
    {
        $inactiveUser = User::query()->create([
            'name' => 'Inactive PRIME',
            'username' => 'inactive.prime',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => false,
        ]);

        $softDeletedUser = User::query()->create([
            'name' => 'Deleted PRIME',
            'username' => 'deleted.prime',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
        $softDeletedUser->delete();

        $variants = [
            'username tidak ditemukan' => [
                'username' => 'tidakada.prime',
                'password' => 'kata-sandi-salah',
            ],
            'password salah' => [
                'username' => 'operator.prime',
                'password' => 'kata-sandi-salah',
            ],
            'akun nonaktif' => [
                'username' => $inactiveUser->username,
                'password' => 'password',
            ],
            'akun soft-deleted' => [
                'username' => $softDeletedUser->username,
                'password' => 'password',
            ],
        ];

        // Semua varian harus menolak authentication dengan pesan generik
        // yang persis sama dan pengguna tetap guest. Pesan dibaca dari
        // session response agar perbandingan benar-benar lintas percobaan.
        foreach ($variants as $label => $credentials) {
            $response = $this->from('/login')->post('/login', $credentials);

            $response->assertRedirect('/login');
            $response->assertSessionHasErrors('username');
            $this->assertGuest();
            $this->assertSame(
                'Username atau password tidak valid.',
                (string) session('errors')->first('username'),
                "Varian {$label} harus memakai pesan generik yang sama.",
            );
        }
    }

    #[DataProvider('invalidRedirectProvider')]
    public function test_invalid_redirect_destinations_fall_back_to_role_default(string $redirectTo): void
    {
        $this->withSession(['redirect_to' => $redirectTo]);

        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machine-access');

        $this->assertAuthenticatedAs($this->operator);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function invalidRedirectProvider(): array
    {
        // URL sintetis host aplikasi prime-google.test (APP_URL testing
        // mengikuti host request). Semua nilai ini harus ditolak.
        return [
            'host eksternal' => ['https://evil.example/machines/MCH-001'],
            'port berbeda' => ['https://prime-google.test:8443/machines/MCH-001'],
            'userinfo' => ['https://admin@prime-google.test/machines/MCH-001'],
            'scheme berbeda' => ['http://prime-google.test/machines/MCH-001'],
            'path traversal' => ['https://prime-google.test/machines/../dashboard'],
            'encoded separator' => ['https://prime-google.test/machines/%2e%2e%2fdashboard'],
            'prefix tanpa route sah' => ['https://prime-google.test/machines/'],
            'route internal lain' => ['https://prime-google.test/dashboard'],
            'mesin tidak ditemukan' => ['https://prime-google.test/machines/MCH-TIDAK-ADA'],
            'encoded slash' => ['https://prime-google.test/machines/MCH%2F001'],
            'encoded backslash' => ['https://prime-google.test/machines/MCH%5C001'],
            'double encoding berbahaya' => ['https://prime-google.test/machines/MCH%252F001'],
            'encoding malformed' => ['https://prime-google.test/machines/MCH%ZZ'],
            'dot segment' => ['https://prime-google.test/machines/..'],
            'control char ter-encoded' => ['https://prime-google.test/machines/MCH%0A001'],
            'encoded query delimiter' => ['https://prime-google.test/machines/MCH%3F001'],
            'encoded fragment delimiter' => ['https://prime-google.test/machines/MCH%23001'],
            'literal slash pada segmen' => ['https://prime-google.test/machines/MCH/001'],
            'literal query pada URL' => ['https://prime-google.test/machines/A?x=1'],
            'literal fragment pada URL' => ['https://prime-google.test/machines/B#1'],
            'literal percent malformed' => ['https://prime-google.test/machines/100%'],
        ];
    }

    public function test_soft_deleted_machine_qr_destination_is_rejected(): void
    {
        $location = Location::query()->create([
            'location_code' => 'LOC-QR-DEL',
            'location_name' => 'Line QR Deleted',
            'is_active' => true,
        ]);
        $machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-QR-DEL-001',
            'machine_name' => 'Mesin QR Terhapus',
            'qr_token' => 'qr-fortify-deleted',
            'is_active' => true,
        ]);
        $machine->delete();

        $this->withSession(['redirect_to' => route('machines.show', $machine->machine_code)]);

        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machine-access');

        $this->assertAuthenticatedAs($this->operator);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string}>
     */
    public static function validQrMachineProvider(): array
    {
        return [
            'operator alfanumerik' => ['operator', 'MCH-QR-101', true, 'active'],
            'admin spasi' => ['admin', 'MCH QR 102', true, 'active'],
            'operator spasi' => ['operator', 'MCH QR 103', true, 'active'],
            'admin unicode' => ['admin', 'MCH-ÜNÏ-104', true, 'active'],
            'operator unicode' => ['operator', 'MCH-ÜNÏ-105', true, 'active'],
            'admin nonaktif' => ['admin', 'MCH-QR-NONAKTIF-106', false, 'inactive'],
            'operator nonaktif' => ['operator', 'MCH-QR-NONAKTIF-107', false, 'inactive'],
            'admin pensiun' => ['admin', 'MCH-QR-PENSIUN-108', false, 'retired'],
            'operator pensiun' => ['operator', 'MCH-QR-PENSIUN-109', false, 'retired'],
        ];
    }

    #[DataProvider('validQrMachineProvider')]
    public function test_qr_destination_is_used_after_normal_login_for_valid_machine_codes(
        string $role,
        string $machineCode,
        bool $isActive,
        string $lifecycleStatus,
    ): void {
        $location = Location::query()->firstOrCreate(
            ['location_code' => 'LOC-QR-VALID'],
            ['location_name' => 'Line QR Valid', 'is_active' => true],
        );
        $machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => $machineCode,
            'machine_name' => 'Mesin QR Valid',
            'qr_token' => 'qr-valid-'.md5($role.$machineCode),
            'is_active' => $isActive,
            'lifecycle_status' => $lifecycleStatus,
        ]);

        $this->get('/qr/'.$machine->qr_token)->assertRedirect('/login');

        $this->post('/login', [
            'username' => $role === 'admin' ? 'admin.prime' : 'operator.prime',
            'password' => 'password',
        ])->assertRedirect(route('machines.show', $machine->machine_code));

        $this->get(route('machines.show', $machine->machine_code))->assertOk();
    }

    public function test_valid_machine_profile_redirect_is_rebuilt_from_route(): void
    {
        $location = Location::query()->create([
            'location_code' => 'LOC-R',
            'location_name' => 'Line Redirect',
            'is_active' => true,
        ]);
        $machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-R-001',
            'machine_name' => 'Mesin Redirect',
            'qr_token' => 'qr-redirect-001',
            'is_active' => true,
        ]);

        $this->withSession([
            'redirect_to' => route('machines.show', $machine),
        ]);

        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect(route('machines.show', $machine));

        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_successful_login_fires_one_login_event_and_clears_limiter(): void
    {
        // Satu login sukses harus menghasilkan tepat satu event Login
        // framework, tidak ada recaller cookie, limiter dibersihkan, dan
        // session Operator dimulai — tanpa efek ganda.
        $this->from('/login')->post('/login', [
            'username' => 'operator.prime',
            'password' => 'kata-sandi-salah',
        ])->assertSessionHasErrors('username');

        $loginEvents = 0;
        Event::listen(Login::class, function () use (&$loginEvents): void {
            $loginEvents++;
        });

        $sessionIdBefore = session()->getId();

        $response = $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
            'remember' => true,
        ]);

        $response->assertRedirect('/machine-access');
        $this->assertSame(1, $loginEvents);
        $response->assertCookieMissing(auth()->guard('web')->getRecallerName());
        $this->assertNotNull(session('operator_session_started_at'));
        $this->assertNotSame($sessionIdBefore, session()->getId());

        // Limiter dibersihkan oleh PrepareAuthenticatedSession setelah
        // sukses: lima kegagalan baru tetap berupa pesan generik, bukan
        // throttle dari percobaan yang sudah dibersihkan.
        $this->post('/logout')->assertRedirect('/login');
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from('/login')->post('/login', [
                'username' => 'operator.prime',
                'password' => 'kata-sandi-salah',
            ])->assertSessionHasErrors('username');
        }
        $this->assertStringContainsString(
            'tidak valid',
            (string) session('errors')->first('username'),
        );
    }

    public function test_app_login_request_forces_remember_false(): void
    {
        // Kontrak unit: request aplikasi yang diikat container untuk
        // Fortify selalu memaksa remember=false terlepas dari input
        // mentah. FormRequest menyelesaikan validasi saat dibuat
        // container, sehingga prepareForValidation benar-benar berjalan.
        $httpRequest = HttpRequest::create('/login', 'POST', [
            'username' => 'operator.prime',
            'password' => 'password',
            'remember' => '1',
        ]);
        $this->app->instance('request', $httpRequest);
        $this->app->instance(HttpRequest::class, $httpRequest);

        $bound = app(LoginRequest::class);

        $this->assertInstanceOf(FortifyLoginRequest::class, $bound);
        $this->assertFalse($bound->boolean('remember'));
    }

    public function test_sixth_failed_login_attempt_within_one_minute_is_throttled(): void
    {
        // Lima percobaan pertama harus gagal sebagai kredensial salah; yang keenam
        // harus ditolak limiter sebelum kredensial diperiksa lagi.
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $response = $this->from('/login')->post('/login', [
                'username' => 'admin.prime',
                'password' => 'kata-sandi-salah',
            ]);

            $response->assertRedirect('/login');
            $response->assertSessionHasErrors('username');
            $this->assertGuest();
        }

        $throttled = $this->from('/login')->post('/login', [
            'username' => 'admin.prime',
            'password' => 'kata-sandi-salah',
        ]);

        // Untuk request form web, LockoutResponse native Fortify melempar
        // ValidationException yang dirender Laravel sebagai redirect
        // kembali ke /login beserta error throttle, bukan halaman 429.
        // Inti kontraknya: percobaan ditolak sebelum credential diperiksa.
        $throttled->assertRedirect('/login');
        $throttled->assertSessionHasErrors('username');
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login.',
            (string) session('errors')->first('username'),
        );
        $this->assertGuest();

        // Password yang benar pun tetap ditolak selama jendela limiter aktif.
        $this->post('/login', [
            'username' => 'admin.prime',
            'password' => 'password',
        ])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_throttle_is_scoped_to_account_and_ip(): void
    {
        // Kunci limiter native Fortify memuat akun dan IP. Kegagalan akun A
        // dari IP X tidak boleh mengunci akun lain pada IP X, tidak boleh
        // mengunci akun A dari IP Y, dan login sukses pada bucket lain tidak
        // boleh membersihkan bucket akun A pada IP X.
        $ipX = '203.0.113.10';
        $ipY = '203.0.113.20';

        $this->withServerVariables(['REMOTE_ADDR' => $ipX]);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from('/login')->post('/login', [
                'username' => 'admin.prime',
                'password' => 'kata-sandi-salah',
            ])->assertSessionHasErrors('username');
        }

        $lockedOnIpX = $this->from('/login')->post('/login', [
            'username' => 'admin.prime',
            'password' => 'password',
        ]);
        $lockedOnIpX->assertRedirect('/login');
        $lockedOnIpX->assertSessionHasErrors('username');
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login.',
            (string) session('errors')->first('username'),
        );
        $this->assertGuest();

        // Akun B dari IP X tetap dapat login.
        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machine-access');
        $this->assertAuthenticatedAs($this->operator);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();

        // Akun A dari IP Y tetap dapat login.
        $this->withServerVariables(['REMOTE_ADDR' => $ipY]);
        $this->post('/login', [
            'username' => 'admin.prime',
            'password' => 'password',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->admin);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();

        // Kedua login sukses di atas tidak membersihkan throttle akun A di IP X.
        $this->withServerVariables(['REMOTE_ADDR' => $ipX]);
        $stillLocked = $this->from('/login')->post('/login', [
            'username' => 'admin.prime',
            'password' => 'password',
        ]);
        $stillLocked->assertRedirect('/login');
        $stillLocked->assertSessionHasErrors('username');
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login.',
            (string) session('errors')->first('username'),
        );
        $this->assertGuest();
    }

    public function test_regular_login_and_logout_do_not_change_auth_session_version(): void
    {
        // Login dan logout normal tidak boleh menaikkan auth_session_version;
        // kenaikan hanya milik aksi pencabutan sesi (reset/deactivate/role).
        $versionBefore = (int) $this->operator->auth_session_version;

        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machine-access');
        $this->assertSame($versionBefore, (int) $this->operator->fresh()->auth_session_version);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertSame($versionBefore, (int) $this->operator->fresh()->auth_session_version);

        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machine-access');
        $this->assertSame($versionBefore, (int) $this->operator->fresh()->auth_session_version);
    }

    public function test_login_can_succeed_again_after_limiter_window_expires(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from('/login')->post('/login', [
                'username' => 'operator.prime',
                'password' => 'kata-sandi-salah',
            ])->assertSessionHasErrors('username');
        }

        $this->travel(61)->seconds();

        $response = $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ]);

        $response->assertRedirect('/machine-access');
        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_throttle_identity_is_normalized_across_username_variants(): void
    {
        // LoginRateLimiter native Fortify memakai identitas ternormalisasi
        // (lowercase + IP) untuk username yang tidak ter-resolve ke akun,
        // misalnya varian casing dari username tersimpan karena pencocokan
        // kredensial tetap case-sensitive. Lima kegagalan pada satu varian
        // harus memblokir varian lain pada IP yang sama.
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from('/login')->post('/login', [
                'username' => 'ADMIN.PRIME',
                'password' => 'kata-sandi-salah',
            ])->assertSessionHasErrors('username');
        }

        $blocked = $this->from('/login')->post('/login', [
            'username' => 'Admin.Prime',
            'password' => 'kata-sandi-salah',
        ]);

        $blocked->assertRedirect('/login');
        $blocked->assertSessionHasErrors('username');
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login.',
            (string) session('errors')->first('username'),
        );
        $this->assertGuest();
    }

    public function test_invalid_redirect_target_is_rejected_and_role_default_used(): void
    {
        $this->withSession(['redirect_to' => 'https://evil.example/phish']);

        $response = $this->post('/login', [
            'username' => 'admin.prime',
            'password' => 'password',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_each_login_records_last_login_and_one_activity_log(): void
    {
        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machine-access');

        $this->assertNotNull($this->operator->fresh()->last_login_at);
        $this->assertSame(1, UserActivityLog::query()
            ->where('module_name', 'auth')
            ->where('action', 'login')
            ->where('record_id', $this->operator->id)
            ->count());
    }

    public function test_guest_identity_is_closed_when_account_logs_in(): void
    {
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Visitor PRIME',
            'session_id' => 'guest-session',
            'login_at' => now(),
        ]);
        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ]);

        // Kontrak existing: login akun menutup GuestSession dan membersihkan
        // identitas Tamu dari session agar tidak tercampur.
        $this->post('/login', [
            'username' => 'admin.prime',
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->assertNotNull($guestSession->fresh()->logout_at);
        $this->assertNull(session('guest_session_id'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_logout_invalidates_session_and_redirects_to_login(): void
    {
        $this->actingAsPrime($this->admin);
        $sessionIdBefore = session()->getId();

        $this->post('/logout')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertNotSame($sessionIdBefore, session()->getId());
    }

    public function test_guest_logout_still_works_after_fortify_integration(): void
    {
        $this->post('/guest-login', ['guest_name' => 'Visitor PRIME'])->assertRedirect('/dashboard');

        $this->post('/logout')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertNull(session('guest_session_id'));
    }

    public function test_qr_machine_page_destination_is_used_after_operator_login(): void
    {
        $location = Location::query()->create([
            'location_code' => 'LOC-QR',
            'location_name' => 'Line QR',
            'is_active' => true,
        ]);
        Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-QR-001',
            'machine_name' => 'Mesin QR',
            'qr_token' => 'qr-fortify-001',
            'is_active' => true,
        ]);

        $this->get('/qr/qr-fortify-001')->assertRedirect('/login');

        $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ])->assertRedirect('/machines/MCH-QR-001');
    }
}
