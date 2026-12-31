<?php

namespace Tests\Feature\Auth;

use App\Models\GuestSession;
use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AuthenticationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected Machine $activeMachine;

    protected Machine $inactiveMachine;

    protected function setUp(): void
    {
        parent::setUp();

        $location = Location::query()->create([
            'location_code' => 'LOC-01',
            'location_name' => 'Line Produksi',
            'is_active' => true,
        ]);

        $this->activeMachine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-001',
            'machine_name' => 'CNC Milling',
            'qr_token' => 'qr-mch-001',
            'is_active' => true,
        ]);

        $this->inactiveMachine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-002',
            'machine_name' => 'Sealing Machine',
            'qr_token' => 'qr-mch-002',
            'is_active' => false,
        ]);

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

    public function test_admin_login_redirects_to_dashboard(): void
    {
        $response = $this->post('/login', [
            'username' => 'admin.prime',
            'password' => 'password',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_login_page_renders_staff_and_guest_access_options(): void
    {
        $response = $this->get('/login');

        // Halaman login kini Inertia/Vue; props bersama tidak boleh membawa
        // material credential apa pun sebelum pengguna mengetik.
        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('old.username', null)
            ->where('old.guest_name', null)
            ->missing('errors.password')
            ->missing('errors.admin_password')
            ->missing('auth.password'));
    }

    public function test_operator_login_redirects_to_machine_access(): void
    {
        $response = $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ]);

        $response->assertRedirect('/machine-access');
        $this->assertAuthenticatedAs($this->operator);
        $this->assertNotNull(session('operator_session_started_at'));
    }

    public function test_guest_login_creates_guest_session_and_redirects_to_dashboard(): void
    {
        $response = $this->post('/guest-login', [
            'guest_name' => 'Visitor PRIME',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertDatabaseHas('guest_sessions', [
            'guest_name' => 'Visitor PRIME',
        ]);
        $this->assertGuest();
    }

    public function test_guest_validation_error_uses_indonesian_message_and_keeps_guest_tab_selected(): void
    {
        $response = $this->from('/login')->post('/guest-login', [
            'guest_name' => '',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('guest_name');

        $loginPage = $this->get('/login');

        // Error tamu diteruskan sebagai props Inertia agar tab tamu dan
        // pesan field dapat dirender ulang oleh komponen Vue.
        $loginPage->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('errors.guest_name', 'Nama lengkap wajib diisi.'));
    }

    public function test_account_login_required_fields_use_indonesian_messages(): void
    {
        $response = $this->from('/login')->post('/login', [
            'username' => '',
            'password' => '',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors(['username', 'password']);
        $this->assertGuest();

        $loginPage = $this->get('/login');

        // Pesan Indonesia yang sama diteruskan lewat props errors; password
        // yang gagal tidak pernah dimasukkan kembali ke old input bersama.
        $loginPage->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('errors.username', 'Username wajib diisi.')
            ->where('old.username', null)
            ->missing('old.password'));
    }

    public function test_account_login_empty_password_uses_indonesian_message(): void
    {
        $response = $this->from('/login')->post('/login', [
            'username' => 'admin.prime',
            'password' => '',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('password');
        $this->assertGuest();

        $loginPage = $this->get('/login');

        $loginPage->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('errors.password', 'Kata sandi wajib diisi.')
            ->missing('old.password'));
    }

    public function test_invalid_credentials_message_remains_unchanged(): void
    {
        $response = $this->from('/login')->post('/login', [
            'username' => 'admin.prime',
            'password' => 'kata-sandi-salah',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('username');
        $this->assertGuest();

        $loginPage = $this->get('/login');

        // Username boleh diisi ulang dari old input non-rahasia, sedangkan
        // password yang salah tidak pernah kembali ke props halaman.
        $loginPage->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('errors.username', 'Username atau password tidak valid.')
            ->where('old.username', 'admin.prime')
            ->missing('old.password'));
    }

    public function test_inactive_user_cannot_login(): void
    {
        $inactiveUser = User::query()->create([
            'name' => 'Inactive User',
            'username' => 'inactive.prime',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => false,
        ]);

        $response = $this->from('/login')->post('/login', [
            'username' => $inactiveUser->username,
            'password' => 'password',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    public function test_inactive_admin_cannot_login_even_with_correct_password(): void
    {
        $inactiveAdmin = User::query()->create([
            'name' => 'Admin Nonaktif',
            'username' => 'admin.nonaktif',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => false,
        ]);

        $response = $this->from('/login')->post('/login', [
            'username' => $inactiveAdmin->username,
            'password' => 'password',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('username');
        $this->assertSame(
            'Username atau password tidak valid.',
            (string) session('errors')->first('username'),
        );
        $this->assertGuest();
    }

    public function test_qr_before_login_redirects_to_login_and_then_machine_page(): void
    {
        $response = $this->get('/qr/qr-mch-001');

        $response->assertRedirect('/login');

        $loginResponse = $this->post('/login', [
            'username' => 'operator.prime',
            'password' => 'password',
        ]);

        $loginResponse->assertRedirect('/machines/MCH-001');
    }

    public function test_qr_after_login_redirects_operator_directly_to_machine_page(): void
    {
        $this->beAs($this->operator);

        $response = $this->get('/qr/qr-mch-001');

        $response->assertRedirect('/machines/MCH-001');
    }

    public function test_guest_scanning_qr_is_redirected_to_dashboard(): void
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

        $response = $this->get('/qr/qr-mch-001');

        $response->assertRedirect('/dashboard');
    }

    public function test_operator_can_access_machine_by_manual_code(): void
    {
        $this->beAs($this->operator);

        $response = $this->post('/machine-access', [
            'machine_code' => 'mch-001',
        ]);

        $response->assertRedirect('/machines/MCH-001');
    }

    public function test_invalid_machine_code_returns_validation_feedback(): void
    {
        $this->beAs($this->operator);

        $response = $this->from('/machine-access')->post('/machine-access', [
            'machine_code' => 'unknown',
        ]);

        $response->assertRedirect('/machine-access');
        $response->assertSessionHasErrors('machine_code');
    }

    public function test_operator_is_blocked_from_dashboard(): void
    {
        $this->beAs($this->operator);

        $response = $this->get('/dashboard');

        $response->assertRedirect('/403');
    }

    public function test_admin_is_blocked_from_machine_access(): void
    {
        $this->beAs($this->admin);

        $response = $this->get('/machine-access');

        $response->assertRedirect('/403');
    }

    public function test_guest_is_blocked_from_machine_page(): void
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

        $response = $this->get('/machines/MCH-001');

        $response->assertRedirect('/403');
    }

    public function test_operator_machine_access_page_renders_inertia_form_and_scanner(): void
    {
        $response = $this->beAs($this->operator)->get('/machine-access');

        // Akses Mesin sekarang Vue/Inertia; POST + CSRF tetap kontrak server.
        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/MachineAccess')
            ->where('role', 'operator')
            ->where('actorName', 'Operator PRIME'));
    }

    public function test_operator_session_expires_after_eight_hours(): void
    {
        $this->beAs($this->operator)
            ->withSession([
                'operator_session_started_at' => now()->subHours(9)->toIso8601String(),
            ]);

        $response = $this->get('/machine-access');

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    /**
     * Autentikasi test dengan snapshot session versi akun saat ini.
     * Tanpa snapshot ini middleware lifecycle B2 menolak session actingAs polos.
     */
    private function beAs(User $user): static
    {
        return $this->actingAs($user)
            ->withSession(['auth_session_version' => (int) $user->fresh()->auth_session_version]);
    }
}
