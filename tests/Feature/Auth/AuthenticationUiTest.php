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

/**
 * Regression UI autentikasi TASK-19.03: halaman login Inertia, redirect
 * GuestSession, dan halaman pengguna tidak membocorkan credential.
 *
 * Login akun tetap melalui pipeline Fortify (username/password). Form Vue
 * memakai POST native sehingga redirect sukses/gagal mengikuti kontrak
 * existing; test ini membuktikan komponen, props errors/old non-rahasia,
 * dan perlindungan credential pada halaman pengguna.
 */
class AuthenticationUiTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create([
            'name' => 'Admin PRIME',
            'username' => 'admin.ui',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator PRIME',
            'username' => 'operator.ui',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);
    }

    public function test_login_page_is_inertia_without_credential_props(): void
    {
        $response = $this->get('/login');

        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('old.username', null)
            ->where('old.guest_name', null)
            ->missing('old.password')
            ->missing('old.admin_password')
            ->missing('errors.username')
            ->missing('errors.password')
            ->missing('errors.guest_name')
            ->where('flash.success', null)
            ->where('flash.error', null)
            ->where('auth.role', null));
    }

    public function test_failed_login_keeps_username_but_never_password_in_old_input(): void
    {
        $response = $this->from('/login')->post('/login', [
            'username' => 'admin.ui',
            'password' => 'kata-sandi-salah-ui',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('username');
        $this->assertGuest();

        $this->get('/login')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('errors.username', 'Username atau password tidak valid.')
            ->where('old.username', 'admin.ui')
            ->missing('old.password'));
    }

    public function test_temporary_account_login_still_redirects_to_change_password(): void
    {
        $temporary = User::query()->create([
            'name' => 'Temporary UI',
            'username' => 'temporary.ui',
            'password' => Hash::make('SandiSementara123'),
            'role' => 'operator',
            'is_active' => true,
        ]);
        $temporary->forceFill([
            'must_change_password' => true,
            'temporary_password_expires_at' => now()->addHours(24),
        ])->save();

        $this->post('/login', [
            'username' => 'temporary.ui',
            'password' => 'SandiSementara123',
        ])->assertRedirect('/account/change-password');

        $this->assertAuthenticatedAs($temporary);
        $this->get('/account/change-password')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->component('Auth/ChangePassword'),
        );
    }

    public function test_qr_intended_destination_is_preserved_after_operator_login(): void
    {
        $location = Location::query()->create([
            'location_code' => 'LOC-UI',
            'location_name' => 'Line UI',
            'is_active' => true,
        ]);
        Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-UI-001',
            'machine_name' => 'Mesin UI',
            'qr_token' => 'qr-ui-001',
            'is_active' => true,
        ]);

        $this->get('/qr/qr-ui-001')->assertRedirect('/login');

        $this->post('/login', [
            'username' => 'operator.ui',
            'password' => 'password',
        ])->assertRedirect('/machines/MCH-UI-001');

        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_guest_login_creates_session_and_blank_name_fails(): void
    {
        $this->from('/login')->post('/guest-login', ['guest_name' => '   '])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('guest_name');
        $this->assertDatabaseCount('guest_sessions', 0);

        $this->get('/login')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Login')
            ->where('errors.guest_name', 'Nama lengkap wajib diisi.'));

        $this->post('/guest-login', ['guest_name' => 'Tamu UI'])
            ->assertRedirect('/dashboard');

        $this->assertDatabaseHas('guest_sessions', ['guest_name' => 'Tamu UI']);
        $this->assertGuest();
        $this->assertNotNull(session('guest_session_id'));
    }

    public function test_guest_name_over_limit_is_rejected(): void
    {
        $this->from('/login')->post('/guest-login', [
            'guest_name' => str_repeat('a', 101),
        ])->assertRedirect('/login')->assertSessionHasErrors('guest_name');

        $this->assertDatabaseCount('guest_sessions', 0);
    }

    public function test_guest_cannot_open_users_page(): void
    {
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Tamu UI',
            'session_id' => 'guest-ui-session',
            'login_at' => now(),
        ]);

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get('/settings/users')->assertRedirect('/403');
    }

    public function test_operator_cannot_open_users_page(): void
    {
        $this->actingAsPrime($this->operator)
            ->get('/settings/users')
            ->assertRedirect('/403');
    }

    public function test_users_page_filters_and_pagination_props_are_allowlisted(): void
    {
        User::query()->create([
            'name' => 'Zeta Admin',
            'username' => 'zeta.admin',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $response = $this->actingAsPrime($this->admin)
            ->get('/settings/users?search=zeta&role=admin&status=active');

        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Users/Index')
            ->where('actorName', 'Admin PRIME')
            ->where('role', 'admin')
            ->where('loadingError', null)
            ->where('filters.search', 'zeta')
            ->where('filters.role', 'admin')
            ->where('filters.status', 'active')
            ->where('users.total', 1)
            ->where('users.per_page', 10)
            ->where('users.current_page', 1)
            ->where('users.last_page', 1)
            ->where('users.from', 1)
            ->where('users.to', 1)
            ->where('users.data.0.username', 'zeta.admin')
            ->where('users.data.0.name', 'Zeta Admin')
            ->where('users.data.0.is_active', true)
            ->missing('users.data.0.password')
            ->missing('users.data.0.remember_token')
            ->missing('users.data.0.temporary_password')
            ->missing('users.data.0.must_change_password')
            ->missing('users.data.1'));
    }

    public function test_reset_password_response_is_one_time_and_not_in_listing_props(): void
    {
        $target = User::query()->create([
            'name' => 'Target UI',
            'username' => 'target.ui',
            'password' => Hash::make('password-lama-target'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $reset = $this->actingAsPrime($this->admin)->patchJson(
            "/settings/users/{$target->id}/reset-password",
            ['admin_password' => 'password'],
            ['Accept' => 'application/json'],
        );

        $reset->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $temporary = $reset->json('temporary_password');
        $this->assertIsString($temporary);
        $this->assertNotSame('', $temporary);
        $this->assertSame($target->fresh()->temporary_password_expires_at?->toIso8601String(), $reset->json('expires_at'));

        $listing = $this->actingAsPrime($this->admin)->get('/settings/users');
        $listing->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Users/Index')
            ->missing('users.data.2.password')
            ->missing('users.data.2.temporary_password'));
        $this->assertStringNotContainsString($temporary, (string) $listing->getContent());
        $this->assertStringNotContainsString('password-lama-target', (string) $listing->getContent());
    }

    public function test_non_admin_cannot_reset_password_via_json(): void
    {
        $target = User::query()->create([
            'name' => 'Target UI',
            'username' => 'target.ui',
            'password' => Hash::make('password-lama-target'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $this->actingAsPrime($this->operator)
            ->patchJson("/settings/users/{$target->id}/reset-password", [
                'admin_password' => 'password',
            ])
            ->assertRedirect('/403');

        $this->assertTrue(Hash::check('password-lama-target', (string) $target->fresh()->password));
        $this->assertFalse((bool) $target->fresh()->must_change_password);
    }
}
