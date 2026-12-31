<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\ForbiddenController;
use App\Http\Middleware\EnsureOperatorSessionLifetime;
use App\Http\Middleware\EnsurePrimeAuthenticated;
use App\Http\Middleware\EnsurePrimeRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfPrimeAuthenticated;
use App\Models\Breakdown;
use App\Models\BreakdownMedia;
use App\Models\GuestSession;
use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Regression TASK-19.03 untuk urutan middleware pada batas autentikasi.
 *
 * Urutan priority aplikasi wajib memastikan session sudah dimulai lalu
 * pemeriksaan autentikasi, lifecycle akun, lifetime Operator, dan role
 * berjalan sebelum SubstituteBindings. Dengan urutan tersebut request
 * tanpa autentikasi, session yang dicabut, akun yang wajib ganti password,
 * dan role yang tidak berhak tidak pernah memperoleh 404 yang membocorkan
 * keberadaan resource, sedangkan pengguna berhak tetap memperoleh 404
 * yang asli untuk resource yang tidak ada. Route QR publik tidak boleh
 * berubah perilakunya akibat penambahan priority ini.
 */
class AuthBoundaryMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected Machine $machine;

    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::query()->create([
            'location_code' => 'LOC-BOUNDARY',
            'location_name' => 'Line Boundary',
            'is_active' => true,
        ]);

        $this->machine = Machine::query()->create([
            'location_id' => $this->location->id,
            'machine_code' => 'MCH-BOUNDARY',
            'machine_name' => 'Boundary Machine',
            'qr_token' => 'qr-boundary',
            'is_active' => true,
        ]);

        $this->admin = $this->makeUser('admin.boundary', 'admin');
        $this->operator = $this->makeUser('operator.boundary', 'operator');
    }

    public function test_middleware_priority_places_prime_boundary_before_binding_substitution(): void
    {
        // Urutan priority adalah kontrak kernel yang dibaca sorter routing.
        // Pemeriksaan ini memastikan middleware PRIME tidak lagi berada
        // setelah SubstituteBindings dalam daftar yang terselesaikan.
        $priority = app(HttpKernel::class)->getMiddlewarePriority();

        $this->assertLessThan(
            array_search(EnsurePrimeAuthenticated::class, $priority, true),
            array_search(StartSession::class, $priority, true)
        );
        $this->assertLessThan(
            array_search(EnsureOperatorSessionLifetime::class, $priority, true),
            array_search(EnsurePrimeAuthenticated::class, $priority, true)
        );
        $this->assertLessThan(
            array_search(EnsurePrimeRole::class, $priority, true),
            array_search(EnsureOperatorSessionLifetime::class, $priority, true)
        );
        $this->assertLessThan(
            array_search(SubstituteBindings::class, $priority, true),
            array_search(EnsurePrimeRole::class, $priority, true)
        );
        $this->assertLessThan(
            array_search(SubstituteBindings::class, $priority, true),
            array_search(RedirectIfPrimeAuthenticated::class, $priority, true)
        );

        // Daftar default framework tetap dipertahankan oleh mekanisme
        // prepend; penambahan middleware PRIME tidak boleh menghapusnya.
        $this->assertContains(EncryptCookies::class, $priority);
        $this->assertContains(Authorize::class, $priority);
    }

    public function test_unauthenticated_html_request_redirects_to_login_for_existing_and_missing_bound_resources(): void
    {
        // Tamu tidak boleh membedakan resource yang ada dan tidak ada:
        // binding yang gagal tidak boleh menghasilkan 404 sebelum auth.
        $this->get('/machines/MCH-BOUNDARY')->assertRedirect('/login');
        $this->get('/machines/MCH-TIDAK-ADA')->assertRedirect('/login');
        $this->get('/pm/executor/MCH-TIDAK-ADA')->assertRedirect('/login');
    }

    public function test_unauthenticated_json_request_returns_401_for_existing_and_missing_bound_resources(): void
    {
        // Konsumen JSON tidak boleh mengikuti redirect HTML maupun
        // membocorkan keberadaan resource melalui 404 binding.
        $this->getJson('/machines/MCH-BOUNDARY')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
        $this->getJson('/machines/MCH-TIDAK-ADA')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_authorized_user_still_receives_404_for_missing_bound_resource(): void
    {
        // Setelah autentikasi dan role lolos, kegagalan binding yang asli
        // tetap harus terlihat sebagai 404 normal.
        $this->beAs($this->admin)
            ->get('/machines/MCH-TIDAK-ADA')
            ->assertNotFound();

        $this->beAs($this->admin)
            ->get('/machines/MCH-BOUNDARY')
            ->assertOk();
    }

    public function test_wrong_role_user_is_denied_without_revealing_missing_resource_and_session_stays_valid(): void
    {
        // Operator tidak berhak atas rute admin-only ber-binding; respons
        // untuk id yang ada dan tidak ada harus identik dan session sah
        // tidak boleh dicabut oleh penolakan role.
        $this->beAs($this->operator)
            ->patch("/pm/master-lokasi/{$this->location->id}/nonaktifkan")
            ->assertForbidden();

        $this->beAs($this->operator)
            ->patch('/pm/master-lokasi/99999/nonaktifkan')
            ->assertForbidden();

        $this->assertAuthenticatedAs($this->operator);
        $this->get('/machine-access')->assertOk();
    }

    public function test_admin_is_blocked_from_pm_executor_and_session_stays_valid(): void
    {
        // Kontrak role: PM Executor hanya untuk Operator. Admin yang
        // mengetahui URL executor tetap ditolak middleware role pada
        // semua verb, dan penolakan ini tidak mencabut session Admin.
        $this->beAs($this->admin)
            ->get('/pm/executor/MCH-BOUNDARY')
            ->assertForbidden();

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/start')
            ->assertForbidden();

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/draft')
            ->assertForbidden();

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/submit')
            ->assertForbidden();

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/media/upload')
            ->assertForbidden();

        $this->beAs($this->admin)
            ->delete('/pm/executor/MCH-BOUNDARY/media/1')
            ->assertForbidden();

        $this->assertAuthenticatedAs($this->admin);
        $this->get('/machines/MCH-BOUNDARY')->assertOk();
    }

    public function test_guest_role_is_blocked_from_operator_and_admin_endpoints(): void
    {
        // Tamu hanya berhak Dashboard. Endpoint Operator dan Admin
        // harus ditolak langsung oleh middleware role, dan sesi Tamu
        // tetap sah setelah penolakan tersebut.
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Visitor Executor',
            'session_id' => 'guest-executor-session',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ]);

        $this->get('/pm/executor/MCH-BOUNDARY')->assertForbidden();
        $this->post('/pm/executor/MCH-BOUNDARY/start')->assertForbidden();
        $this->get('/machine-access')->assertForbidden();
        $this->get('/pm/review')->assertForbidden();
        $this->get('/report/pm')->assertForbidden();
        $this->get('/settings/users')->assertForbidden();

        $this->assertSame($guestSession->id, session('guest_session_id'));
        $this->get('/dashboard')->assertOk();
    }

    public function test_guest_role_is_denied_without_revealing_missing_resource_and_guest_session_stays_valid(): void
    {
        // Sesi Tamu dari alur QR tetap sah setelah penolakan role, dan
        // keberadaan mesin tidak boleh terungkap melalui perbedaan 404.
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Visitor Boundary',
            'session_id' => 'guest-boundary-session',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ]);

        $this->get('/machines/MCH-BOUNDARY')->assertForbidden();
        $this->get('/machines/MCH-TIDAK-ADA')->assertForbidden();

        $this->assertSame($guestSession->id, session('guest_session_id'));
        $this->get('/dashboard')->assertOk();
    }

    public function test_revoked_session_is_denied_before_binding_for_html_and_json(): void
    {
        // Snapshot versi session yang usang harus dicabut sebelum binding,
        // sehingga resource yang hilang tidak menghasilkan 404.
        $this->be($this->operator);
        $this->withSession([
            'auth_session_version' => (int) $this->operator->auth_session_version + 99,
        ]);

        $this->get('/machines/MCH-TIDAK-ADA')->assertRedirect('/login');
        $this->assertGuest();

        $this->be($this->operator);
        $this->withSession([
            'auth_session_version' => (int) $this->operator->auth_session_version + 99,
        ]);

        $this->getJson('/machines/MCH-TIDAK-ADA')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_inactive_account_session_is_revoked_before_binding(): void
    {
        // Akun nonaktif kehilangan session pada request berikutnya,
        // termasuk request ke resource ber-binding yang tidak ada.
        $inactive = $this->makeUser('operator.nonaktif.boundary', 'operator', isActive: false);

        $this->beAs($inactive)
            ->get('/machines/MCH-TIDAK-ADA')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_expired_temporary_password_is_revoked_before_binding(): void
    {
        // Password sementara yang kedaluwarsa mencabut session bahkan
        // untuk route ganti password dan resource ber-binding yang hilang.
        $operator = $this->makeTemporaryUser('operator.kedaluwarsa.boundary', now()->subMinute());

        $this->beAs($operator)
            ->get('/machines/MCH-TIDAK-ADA')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_valid_temporary_password_is_forced_to_change_password_before_binding(): void
    {
        // Akun sementara yang masih valid hanya boleh membuka route ganti
        // password dan logout; pemeriksaan ini berjalan sebelum binding
        // sehingga mesin yang hilang tidak menghasilkan 404.
        $operator = $this->makeTemporaryUser('operator.sementara.boundary', now()->addHours(24));

        $this->beAs($operator)
            ->get('/machines/MCH-BOUNDARY')
            ->assertForbidden()
            ->assertSee('Password sementara wajib diganti.');

        $this->beAs($operator)
            ->get('/machines/MCH-TIDAK-ADA')
            ->assertForbidden();

        $this->beAs($operator)
            ->getJson('/machines/MCH-BOUNDARY')
            ->assertForbidden();

        // Session akun sementara tetap sah untuk route yang diizinkan.
        $this->assertAuthenticatedAs($operator);
        $this->get('/account/change-password')->assertOk();
    }

    public function test_public_qr_route_keeps_existing_unauthenticated_behaviour(): void
    {
        // Prioritas middleware hanya menyusun ulang middleware yang sudah
        // terdaftar pada route; route QR publik tidak boleh tiba-tiba
        // memerlukan login atau mengembalikan 401 JSON.
        $this->get('/qr/qr-boundary')->assertRedirect('/login');
    }

    /**
     * Autentikasi test dengan snapshot session versi akun saat ini.
     * Tanpa snapshot ini middleware lifecycle menolak session actingAs polos.
     */
    private function beAs(User $user): static
    {
        return $this->actingAs($user)
            ->withSession(['auth_session_version' => (int) $user->fresh()->auth_session_version]);
    }

    public function test_wrong_role_html_request_renders_forbidden_page_with_role_based_action(): void
    {
        // Penolakan role kini berupa halaman Vue berstatus 403, bukan
        // redirect ke halaman terpisah. Tombol kembali mengikuti peran sah
        // dan sesi pengguna tidak dicabut oleh penolakan.
        $this->beAs($this->operator)
            ->get('/settings/users')
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Forbidden')
                ->where('title', 'Akses tidak diizinkan')
                ->where('message', 'Anda tidak memiliki izin untuk membuka halaman ini.')
                ->where('actionLabel', 'Kembali ke Akses Mesin')
                ->where('actionHref', route('machine-access')));

        $this->assertAuthenticatedAs($this->operator);
        $this->get('/machine-access')->assertOk();

        $this->beAs($this->admin)
            ->get('/machine-access')
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Forbidden')
                ->where('actionLabel', 'Kembali ke Dashboard')
                ->where('actionHref', route('dashboard')));
    }

    public function test_wrong_role_inertia_request_receives_inertia_forbidden_page_with_403(): void
    {
        $response = $this->beAs($this->operator)
            ->withHeaders([
                'X-Inertia' => 'true',
                'X-Inertia-Version' => $this->currentInertiaVersion(),
            ])
            ->get('/settings/users');

        $response->assertForbidden()
            ->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'Auth/Forbidden')
            ->assertJsonPath('props.actionLabel', 'Kembali ke Akses Mesin')
            ->assertJsonPath('props.actionHref', route('machine-access'));

        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_stale_inertia_asset_version_reloads_with_409_then_renders_forbidden(): void
    {
        $staleHeaders = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => 'versi-aset-basi',
        ];

        $stale = $this->beAs($this->operator)
            ->withHeaders($staleHeaders)
            ->get('/settings/users');

        $stale->assertStatus(409);
        $location = (string) $stale->headers->get('X-Inertia-Location');
        $this->assertSame(url('/settings/users'), $location);
        $this->assertSame($this->currentInertiaVersion(), (string) $stale->headers->get('X-Inertia-Version'));

        $reload = $this->beAs($this->operator)
            ->withHeaders([
                'X-Inertia' => 'true',
                'X-Inertia-Version' => (string) $stale->headers->get('X-Inertia-Version'),
            ])
            ->get('/settings/users');

        $reload->assertForbidden()
            ->assertJsonPath('component', 'Auth/Forbidden')
            ->assertJsonPath('props.actionLabel', 'Kembali ke Akses Mesin')
            ->assertJsonPath('props.actionHref', route('machine-access'));

        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_stale_inertia_version_does_not_turn_forbidden_mutation_into_409(): void
    {
        $before = User::query()->count();

        $response = $this->beAs($this->operator)
            ->withHeaders([
                'X-Inertia' => 'true',
                'X-Inertia-Version' => 'versi-aset-basi',
            ])
            ->post('/settings/users', [
                'name' => 'Tidak Boleh Dibuat',
                'username' => 'tidak.boleh.dibuat',
                'role' => 'operator',
                'password' => 'PasswordKuat123',
                'password_confirmation' => 'PasswordKuat123',
            ]);

        $response->assertForbidden();
        $this->assertSame($before, User::query()->count());
        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_wrong_role_json_request_receives_safe_json_403(): void
    {
        $response = $this->beAs($this->operator)->getJson('/settings/users');

        $response->assertForbidden()
            ->assertHeader('content-type', 'application/json')
            ->assertExactJson(['message' => ForbiddenController::JSON_MESSAGE]);

        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_guest_session_role_denial_keeps_session_and_uses_dashboard_action(): void
    {
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Visitor Denial',
            'session_id' => 'guest-denial-session',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ]);

        $this->get('/machine-access')
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Forbidden')
                ->where('actionLabel', 'Kembali ke Dashboard')
                ->where('actionHref', route('dashboard')));

        $this->getJson('/pm/executor/MCH-BOUNDARY')
            ->assertForbidden()
            ->assertExactJson(['message' => ForbiddenController::JSON_MESSAGE]);

        $this->assertSame($guestSession->id, session('guest_session_id'));
        $this->get('/dashboard')->assertOk();
    }

    public function test_role_denial_is_audited_once_and_direct_forbidden_route_renders_page(): void
    {
        $this->beAs($this->operator)->get('/settings/users')->assertForbidden();

        $this->assertSame(1, UserActivityLog::query()
            ->where('module_name', 'authorization')
            ->where('action', 'access_denied')
            ->count());

        $this->get('/403')
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Forbidden')
                ->where('actionLabel', 'Kembali ke Akses Mesin')
                ->where('actionHref', route('machine-access')));

        // Membuka halaman penolakan tidak boleh menulis audit kedua.
        $this->assertSame(1, UserActivityLog::query()
            ->where('module_name', 'authorization')
            ->where('action', 'access_denied')
            ->count());
        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_admin_without_manage_ai_receives_forbidden_page_from_gate_and_cannot_mutate(): void
    {
        $admin = $this->makeUser('admin.noai.boundary', 'admin');

        $gatePage = $this->beAs($admin)
            ->get('/settings/ai/providers');
        $gatePage->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Forbidden')
                ->where('actionLabel', 'Kembali ke Dashboard')
                ->where('actionHref', route('dashboard')));
        $this->assertSecurityHeaders($gatePage);

        $gateJson = $this->beAs($admin)
            ->postJson('/settings/ai/providers', ['provider' => 'gemini']);
        $gateJson->assertForbidden()
            ->assertExactJson(['message' => ForbiddenController::JSON_MESSAGE]);
        $this->assertSecurityHeaders($gateJson);

        $this->assertDatabaseCount('ai_provider_configurations', 0);
        $this->assertDatabaseCount('ai_provider_configuration_revisions', 0);
        $this->assertAuthenticatedAs($admin);

        // manage_ai terpisah dari akses Assistant: Admin aktif tanpa manage_ai tetap diterima.
        $this->get('/assistant')->assertOk();
    }

    public function test_operator_and_guest_are_denied_from_assistant_without_mutation(): void
    {
        $this->beAs($this->operator)
            ->get('/assistant')
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Forbidden')
                ->where('actionLabel', 'Kembali ke Akses Mesin')
                ->where('actionHref', route('machine-access')));

        $this->beAs($this->operator)
            ->postJson('/assistant/conversations')
            ->assertForbidden()
            ->assertExactJson(['message' => ForbiddenController::JSON_MESSAGE]);

        $this->assertDatabaseCount('agent_conversations', 0);
        $this->assertAuthenticatedAs($this->operator);

        auth()->logout();
        $this->flushSession();

        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Visitor Assistant Denial',
            'session_id' => 'guest-assistant-denial-session',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ]);

        $this->get('/assistant')
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Forbidden')
                ->where('actionLabel', 'Kembali ke Dashboard')
                ->where('actionHref', route('dashboard')));

        $this->deleteJson('/assistant/conversations/999')
            ->assertForbidden()
            ->assertExactJson(['message' => ForbiddenController::JSON_MESSAGE]);

        $this->assertDatabaseCount('agent_conversations', 0);
        $this->assertSame($guestSession->id, session('guest_session_id'));
    }

    public function test_exception_403_keeps_security_headers_and_does_not_serve_private_media(): void
    {
        $breakdown = Breakdown::query()->create([
            'breakdown_code' => 'BRK-EXC-403',
            'machine_id' => $this->machine->id,
            'machine_name_snapshot' => $this->machine->machine_name,
            'location_name_snapshot' => $this->location->location_name,
            'problem' => 'Fixture exception 403',
            'status' => 'open',
            'breakdown_at' => now(),
            'created_by' => $this->operator->id,
            'created_by_name_snapshot' => $this->operator->name,
        ]);
        $media = BreakdownMedia::query()->create([
            'breakdown_id' => $breakdown->id,
            'file_type' => 'photo',
            'file_path' => 'breakdown-media/rahasia-403.jpg',
            'original_file_path' => 'breakdown-media/rahasia-403.jpg',
            'file_name' => 'rahasia-403.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 10,
            'original_file_size' => 10,
            'compressed_file_size' => 10,
        ]);

        $html = $this->beAs($this->operator)->get(route('media.breakdown.preview', $media));
        $html->assertForbidden();
        $this->assertSecurityHeaders($html);
        $this->assertStringNotContainsString('rahasia-403', (string) $html->getContent());

        $json = $this->beAs($this->operator)->getJson(route('media.breakdown.preview', $media));
        $json->assertForbidden();
        $this->assertSecurityHeaders($json);
        $this->assertStringNotContainsString('rahasia-403', (string) $json->getContent());
    }

    private function currentInertiaVersion(): string
    {
        return (string) app(HandleInertiaRequests::class)->version(request());
    }

    private function assertSecurityHeaders(TestResponse $response): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Content-Security-Policy');
        $this->assertStringContainsString('camera=(self)', (string) $response->headers->get('Permissions-Policy'));
        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy-Report-Only'));
    }

    private function makeUser(string $username, string $role, bool $isActive = true): User
    {
        return User::query()->create([
            'name' => ucwords(str_replace('.', ' ', $username)),
            'username' => $username,
            'password' => Hash::make('password-boundary-kuat'),
            'role' => $role,
            'is_active' => $isActive,
        ]);
    }

    private function makeTemporaryUser(string $username, mixed $expiresAt): User
    {
        $user = $this->makeUser($username, 'operator');
        $user->forceFill([
            'must_change_password' => true,
            'temporary_password_expires_at' => $expiresAt,
        ])->save();

        return $user->fresh();
    }
}
