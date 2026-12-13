<?php

namespace Tests\Feature\Feature\Settings;

use App\Models\GuestSession;
use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class UserSettingTest extends TestCase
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

    public function test_admin_can_access_user_setting_page(): void
    {
        $response = $this->actingAsPrime($this->admin)->get('/settings/users');

        // Halaman pengguna kini Inertia/Vue dengan kontrak paginator
        // allowlist; tidak ada credential yang boleh muncul pada props.
        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Users/Index')
            ->where('actorName', $this->admin->name)
            ->where('role', 'admin')
            ->where('loadingError', null)
            ->where('filters.search', '')
            ->where('filters.role', '')
            ->where('filters.status', '')
            ->where('users.per_page', 10)
            ->where('users.total', 2)
            ->where('users.current_page', 1)
            ->where('flash.success', null)
            ->where('flash.error', null)
            ->has('users.data', 2)
            ->where('users.data.0.username', 'admin.prime')
            ->where('users.data.0.role', 'admin')
            ->where('users.data.0.is_active', true)
            ->where('users.data.1.username', 'operator.prime')
            ->missing('users.data.0.password')
            ->missing('users.data.0.temporary_password')
            ->missing('users.data.0.remember_token'));
    }

    public function test_operator_and_guest_cannot_access_user_setting_page(): void
    {
        $guestSession = GuestSession::query()->create([
            'guest_name' => 'Guest PRIME',
            'session_id' => 'guest-session',
            'login_at' => now(),
        ]);

        $this->actingAsPrime($this->operator)
            ->get('/settings/users')
            ->assertRedirect('/403');

        $this->withSession([
            'guest_session_id' => $guestSession->id,
            'guest_name' => $guestSession->guest_name,
        ])->get('/settings/users')->assertRedirect('/403');

        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'authorization',
            'action' => 'access_denied',
        ]);
    }

    public function test_listing_supports_search_and_filters(): void
    {
        User::query()->create([
            'name' => 'Supervisor Admin',
            'username' => 'super.admin',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_active' => false,
        ]);

        User::query()->create([
            'name' => 'Teknisi Operator',
            'username' => 'teknisi.opr',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $response = $this->actingAsPrime($this->admin)->get('/settings/users?search=super&role=admin&status=inactive');

        // Filter search/role/status diterapkan server sebelum props dibuat;
        // komponen halaman hanya menerima baris yang lolos filter.
        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Users/Index')
            ->where('filters.search', 'super')
            ->where('filters.role', 'admin')
            ->where('filters.status', 'inactive')
            ->where('users.total', 1)
            ->where('users.data.0.name', 'Supervisor Admin')
            ->where('users.data.0.username', 'super.admin')
            ->where('users.data.0.is_active', false)
            ->missing('users.data.1'));
    }

    public function test_listing_uses_ten_rows_per_page(): void
    {
        foreach (range(1, 11) as $index) {
            User::query()->create([
                'name' => "User {$index}",
                'username' => "user.{$index}",
                'password' => Hash::make('password'),
                'role' => 'operator',
                'is_active' => true,
            ]);
        }

        $response = $this->actingAsPrime($this->admin)->get('/settings/users');

        // Paginasi server memakai 10 baris per halaman; metadata from/to
        // menjadi sumber teks "Menampilkan 1-10 dari total 13 data".
        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Users/Index')
            ->where('users.per_page', 10)
            ->where('users.total', 13)
            ->where('users.from', 1)
            ->where('users.to', 10)
            ->where('users.current_page', 1)
            ->where('users.last_page', 2)
            ->has('users.data', 10));
    }

    public function test_admin_can_create_user_and_username_must_be_unique(): void
    {
        $this->travelTo(now()->startOfSecond());
        $createResponse = $this->actingAsPrime($this->admin)->postJson('/settings/users', [
            'name' => 'Budi Santoso',
            'username' => 'budi.ops',
            'role' => 'operator',
            'is_active' => '1',
        ]);

        $createResponse->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $password = $createResponse->json('temporary_password');
        $this->assertIsString($password);
        $this->assertSame(12, strlen($password));
        $user = User::query()->where('username', 'budi.ops')->firstOrFail();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertTrue($user->temporary_password_expires_at->equalTo(now()->addHours(24)));
        $this->assertSame($user->temporary_password_expires_at->toIso8601String(), $createResponse->json('expires_at'));
        $this->assertNotSame($password, $user->getRawOriginal('password'));
        // Password sementara hanya boleh tampil pada response create;
        // halaman daftar berikutnya tidak boleh memuatnya pada props.
        $listingResponse = $this->actingAsPrime($this->admin)->get('/settings/users');
        $listingResponse->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Users/Index')
            ->has('users.data')
            ->missing('users.data.0.password')
            ->missing('users.data.0.temporary_password')
            ->missing('users.data.2.password'));
        $this->assertStringNotContainsString($password, (string) $listingResponse->getContent());
        $this->assertStringNotContainsString($password, (string) UserActivityLog::query()->latest('id')->firstOrFail()->toJson());

        $this->assertDatabaseHas('users', [
            'name' => 'Budi Santoso',
            'username' => 'budi.ops',
            'role' => 'operator',
            'is_active' => true,
        ]);

        $this->actingAsPrime($this->admin)->postJson('/settings/users', [
            'name' => 'Budi Duplicate',
            'username' => 'budi.ops',
            'role' => 'admin',
            'is_active' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('username');

        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'pengaturan_user',
            'action' => 'create',
        ]);
    }

    public function test_lifecycle_migration_preserves_existing_accounts_through_down_and_up(): void
    {
        $migration = require database_path('migrations/2026_12_12_105338_add_account_lifecycle_to_users_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('users', 'must_change_password'));

        $migration->up();
        $this->assertFalse($this->admin->fresh()->must_change_password);
        $this->assertNull($this->admin->fresh()->temporary_password_expires_at);
        $this->assertSame('admin.prime', $this->admin->fresh()->username);
    }

    public function test_temporary_account_cannot_access_business_routes_but_can_logout(): void
    {
        $this->operator->forceFill([
            'must_change_password' => true,
            'temporary_password_expires_at' => now()->addHours(24),
        ])->save();

        $this->actingAsPrime($this->operator)->get('/machine-access')->assertForbidden();
        $this->actingAsPrime($this->operator)->getJson('/calendar/events')->assertForbidden();
        $this->actingAsPrime($this->operator)->post('/logout')->assertRedirect('/login');
        $this->actingAsPrime($this->admin)->get('/settings/users')->assertOk();
    }

    public function test_create_without_json_does_not_issue_a_password(): void
    {
        $this->actingAsPrime($this->admin)->post('/settings/users', [
            'name' => 'Contoh',
            'username' => 'no.javascript',
            'role' => 'operator',
            'is_active' => true,
        ])->assertStatus(406);
        $this->assertDatabaseMissing('users', ['username' => 'no.javascript']);
    }

    public function test_operator_and_guest_cannot_create_users_directly(): void
    {
        $data = ['name' => 'Contoh', 'username' => 'contoh.user', 'role' => 'admin', 'is_active' => true];
        $this->actingAsPrime($this->operator)->postJson('/settings/users', $data)->assertRedirect('/403');
        $this->post('/logout');
        // Konsumen JSON yang belum login memperoleh 401, bukan redirect HTML.
        $this->postJson('/settings/users', $data)->assertUnauthorized();
        $guest = GuestSession::query()->create([
            'guest_name' => 'Tamu PRIME',
            'session_id' => 'guest-create-test',
            'login_at' => now(),
        ]);
        $this->withSession(['guest_session_id' => $guest->id, 'guest_name' => $guest->guest_name])
            ->postJson('/settings/users', $data)->assertRedirect('/403');
        $this->assertDatabaseMissing('users', ['username' => 'contoh.user']);
    }

    public function test_admin_can_edit_user_and_reset_password(): void
    {
        $user = User::query()->create([
            'name' => 'Dimas',
            'username' => 'dimas',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $updateResponse = $this->actingAsPrime($this->admin)->put("/settings/users/{$user->id}", [
            'name' => 'Dimas Updated',
            'username' => 'dimas.updated',
            'role' => 'admin',
            'is_active' => '0',
        ]);

        $updateResponse->assertRedirect('/settings/users');
        $updateResponse->assertSessionHas('flash_success', 'Data user berhasil diperbarui.');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Dimas Updated',
            'username' => 'dimas.updated',
            'role' => 'admin',
            'is_active' => false,
        ]);

        $resetResponse = $this->actingAsPrime($this->admin)->patchJson("/settings/users/{$user->id}/reset-password", [
            'admin_password' => 'password',
        ], ['Accept' => 'application/json']);

        $resetResponse->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $temporary = $resetResponse->json('temporary_password');
        $this->assertIsString($temporary);
        $this->assertSame(12, mb_strlen($temporary));

        $freshUser = $user->fresh();
        $this->assertTrue(Hash::check($temporary, (string) $freshUser->password));
        $this->assertTrue($freshUser->must_change_password);
        $this->assertNull($freshUser->remember_token);

        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'pengaturan_user',
            'action' => 'update',
            'record_id' => $user->id,
        ]);

        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'pengaturan_user',
            'action' => 'reset_password',
            'record_id' => $user->id,
        ]);
    }

    public function test_admin_can_deactivate_activate_and_delete_user(): void
    {
        $managedUser = User::query()->create([
            'name' => 'Agus',
            'username' => 'agus',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => true,
        ]);

        $this->actingAsPrime($this->admin)->patch("/settings/users/{$managedUser->id}/nonaktifkan")
            ->assertRedirect('/settings/users')
            ->assertSessionHas('flash_success', 'User berhasil dinonaktifkan.');

        $this->assertDatabaseHas('users', [
            'id' => $managedUser->id,
            'is_active' => false,
        ]);

        $this->actingAsPrime($this->admin)->patch("/settings/users/{$managedUser->id}/aktifkan")
            ->assertRedirect('/settings/users')
            ->assertSessionHas('flash_success', 'User berhasil diaktifkan.');

        $this->actingAsPrime($this->admin)->delete("/settings/users/{$managedUser->id}")
            ->assertRedirect('/settings/users')
            ->assertSessionHas('flash_success', 'User berhasil dihapus.');

        $this->assertDatabaseMissing('users', ['id' => $managedUser->id]);

        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'pengaturan_user',
            'action' => 'deactivate',
            'record_id' => $managedUser->id,
        ]);

        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'pengaturan_user',
            'action' => 'activate',
            'record_id' => $managedUser->id,
        ]);

        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'pengaturan_user',
            'action' => 'delete',
            'record_id' => $managedUser->id,
        ]);
    }

    public function test_nonactive_user_cannot_login(): void
    {
        $inactiveUser = User::query()->create([
            'name' => 'Inactive User',
            'username' => 'inactive.user',
            'password' => Hash::make('password'),
            'role' => 'operator',
            'is_active' => false,
        ]);

        $response = $this->post('/login', [
            'username' => $inactiveUser->username,
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors('username');
        $this->assertGuest();
    }
}
