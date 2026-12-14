<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\EnsureOperatorSessionLifetime;
use App\Http\Middleware\EnsurePrimeAuthenticated;
use App\Http\Middleware\EnsurePrimeRole;
use App\Http\Middleware\RedirectIfPrimeAuthenticated;
use App\Models\GuestSession;
use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Hash;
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
            ->assertRedirect('/403');

        $this->beAs($this->operator)
            ->patch('/pm/master-lokasi/99999/nonaktifkan')
            ->assertRedirect('/403');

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
            ->assertRedirect('/403');

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/start')
            ->assertRedirect('/403');

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/draft')
            ->assertRedirect('/403');

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/submit')
            ->assertRedirect('/403');

        $this->beAs($this->admin)
            ->post('/pm/executor/MCH-BOUNDARY/media/upload')
            ->assertRedirect('/403');

        $this->beAs($this->admin)
            ->delete('/pm/executor/MCH-BOUNDARY/media/1')
            ->assertRedirect('/403');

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

        $this->get('/pm/executor/MCH-BOUNDARY')->assertRedirect('/403');
        $this->post('/pm/executor/MCH-BOUNDARY/start')->assertRedirect('/403');
        $this->get('/machine-access')->assertRedirect('/403');
        $this->get('/pm/review')->assertRedirect('/403');
        $this->get('/report/pm')->assertRedirect('/403');
        $this->get('/settings/users')->assertRedirect('/403');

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

        $this->get('/machines/MCH-BOUNDARY')->assertRedirect('/403');
        $this->get('/machines/MCH-TIDAK-ADA')->assertRedirect('/403');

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
