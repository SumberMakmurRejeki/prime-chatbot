<?php

namespace Tests\Feature\Feature\Settings;

use App\Models\User;
use App\Services\Settings\AiManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AiManagerTest extends TestCase
{
    use RefreshDatabase;

    protected User $manager;

    protected User $admin;

    protected User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->makeUser('manager', 'admin', true, true);
        $this->admin = $this->makeUser('ordinary-admin', 'admin');
        $this->operator = $this->makeUser('operator', 'operator');
        config(['session.driver' => 'database']);
        app('session')->forgetDrivers();
    }

    public function test_array_sessions_fail_closed_without_capability_change_or_success_audit(): void
    {
        $target = $this->makeUser('array-target', 'admin');
        config(['session.driver' => 'array']);
        app('session')->forgetDrivers();

        $response = $this->actingAsPrime($this->manager)->post('/settings/ai/managers', [
            'target_user_id' => $target->id,
            'current_password' => 'password',
        ]);
        $response->assertSessionHasErrors('session');

        $revokeResponse = $this->actingAsPrime($this->manager)->delete('/settings/ai/managers/'.$this->manager->id, [
            'current_password' => 'password',
        ]);
        $revokeResponse->assertSessionHasErrors('session');

        $this->assertTrue($this->manager->fresh()->manage_ai);
        $this->assertFalse($target->fresh()->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'grant']);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'revoke']);
    }

    public function test_only_active_capable_admin_can_view_manager_screen_and_sidebar_link(): void
    {
        $this->actingAsPrime($this->operator)->get('/settings/ai/managers')->assertRedirect('/403');
        $this->actingAsPrime($this->admin)->get('/settings/ai/managers')->assertForbidden();
        $this->actingAsPrime($this->operator)->post('/settings/ai/managers', ['target_user_id' => $this->manager->id, 'current_password' => 'password'])->assertRedirect('/403');
        $this->actingAsPrime($this->admin)->post('/settings/ai/managers', [
            'target_user_id' => $this->operator->id,
            'current_password' => 'password',
        ])->assertForbidden();
        $this->actingAsPrime($this->admin)->delete('/settings/ai/managers/'.$this->manager->id, ['current_password' => 'password'])->assertForbidden();
        $this->assertFalse($this->operator->fresh()->manage_ai);
        $this->assertTrue($this->manager->fresh()->manage_ai);
        // Jalur lama khusus Pengelola AI kini diarahkan ke halaman
        // Pengaturan User; pengelolaan kapabilitas hidup di sana.
        $this->actingAsPrime($this->manager)->get('/settings/ai/managers')
            ->assertRedirect(route('settings-users.index'));
        $this->actingAsPrime($this->manager)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard')
            ->where('manageAi', true));
        $this->actingAsPrime($this->admin)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard')
            ->where('manageAi', false));
        $this->manager->forceFill(['is_active' => false])->save();
        // Akun nonaktif dicabut session-nya oleh middleware lifecycle B2
        // dan diarahkan ke login, bukan 403 authorization existing.
        $this->actingAsPrime($this->manager)->get('/settings/ai/managers')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_manager_grant_requires_password_and_active_admin_and_revokes_target_sessions(): void
    {
        $target = $this->makeUser('target', 'admin');
        $operator = $this->makeUser('active-op', 'operator');
        $inactiveAdmin = $this->makeUser('inactive-admin-grant', 'admin', false);
        $this->insertSessions($target, ['s1', 's2']);

        $this->actingAsPrime($this->manager)->post('/settings/ai/managers', [
            'target_user_id' => $target->id,
            'current_password' => 'wrong',
        ])->assertSessionHasErrors('current_password');
        $this->assertFalse($target->fresh()->manage_ai);

        $this->actingAsPrime($this->manager)->post('/settings/ai/managers', [
            'target_user_id' => $operator->id,
            'current_password' => 'password',
        ])->assertSessionHasErrors('user');
        $this->actingAsPrime($this->manager)->post('/settings/ai/managers', [
            'target_user_id' => $inactiveAdmin->id,
            'current_password' => 'password',
        ])->assertSessionHasErrors('user');
        $this->actingAsPrime($this->manager)->post('/settings/ai/managers', [
            'target_user_id' => $target->id,
            'current_password' => 'password',
        ])->assertRedirect();
        $this->assertTrue($target->fresh()->manage_ai);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'grant']);
        $this->assertAuditRowExcludesSecrets('grant', $target->id, ['s1', 's2']);
        $log = DB::table('user_activity_logs')->where('module_name', 'ai_manager')->where('action', 'grant')->first();
        $this->assertSame(['manage_ai' => false], json_decode((string) $log->old_values, true));
        $this->assertSame(['manage_ai' => true], json_decode((string) $log->new_values, true));
    }

    public function test_revoking_another_manager_removes_sessions_and_audits_only_safe_capability_values(): void
    {
        $target = $this->makeUser('revoked-manager', 'admin', true, true);
        $this->insertSessions($target, ['revoked-session']);

        $this->actingAsPrime($this->manager)->delete('/settings/ai/managers/'.$target->id, [
            'current_password' => 'password',
        ])->assertRedirect(route('settings-ai-managers.index'));

        $this->assertFalse($target->fresh()->manage_ai);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertAuditRowExcludesSecrets('revoke', $target->id, ['revoked-session']);
        $log = DB::table('user_activity_logs')->where('module_name', 'ai_manager')->where('action', 'revoke')->first();
        $this->assertSame(['manage_ai' => true], json_decode((string) $log->old_values, true));
        $this->assertSame(['manage_ai' => false], json_decode((string) $log->new_values, true));
    }

    public function test_manager_grant_deletes_sessions_from_configured_connection_and_table(): void
    {
        $connectionName = 'ai_session_test';
        $previousConnection = config('session.connection');
        $previousTable = config('session.table');
        $previousDatabaseConnection = config("database.connections.{$connectionName}");
        $target = $this->makeUser('custom-session-target', 'admin');
        $databasePath = tempnam(sys_get_temp_dir(), 'ai-session-test-');

        try {
            config([
                "database.connections.{$connectionName}" => [
                    'driver' => 'sqlite',
                    'database' => $databasePath,
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
                'session.connection' => $connectionName,
                'session.table' => 'configured_sessions',
            ]);
            DB::purge($connectionName);
            DB::connection($connectionName)->statement('CREATE TABLE configured_sessions (id VARCHAR(255) PRIMARY KEY, user_id INTEGER)');
            DB::connection($connectionName)->table('configured_sessions')->insert([
                'id' => 'custom-session-row',
                'user_id' => $target->id,
            ]);

            $request = Request::create('/settings/ai/managers', 'POST');
            $request->setLaravelSession(app('session')->driver());
            app(AiManagerService::class)->grant($request, $target->id);

            $this->assertDatabaseMissing('configured_sessions', ['user_id' => $target->id], $connectionName);
            $this->assertTrue($target->fresh()->manage_ai);
        } finally {
            DB::disconnect($connectionName);
            DB::purge($connectionName);
            config([
                "database.connections.{$connectionName}" => $previousDatabaseConnection,
                'session.connection' => $previousConnection,
                'session.table' => $previousTable,
            ]);
            if (is_file($databasePath)) {
                unlink($databasePath);
            }
        }
    }

    public function test_revoke_requires_password_and_self_revoke_works_while_another_manager_remains(): void
    {
        $other = $this->makeUser('other-manager', 'admin', true, true);
        $this->insertSessions($this->manager, ['m1', 'm2']);
        $this->actingAsPrime($this->manager)->delete('/settings/ai/managers/'.$this->manager->id, [
            'current_password' => 'bad',
        ])->assertSessionHasErrors('current_password');
        $this->assertTrue($this->manager->fresh()->manage_ai);

        $this->actingAsPrime($this->manager)->delete('/settings/ai/managers/'.$this->manager->id, [
            'current_password' => 'password',
        ])->assertRedirect(route('login'));
        $this->assertFalse($this->manager->fresh()->manage_ai);
        $this->assertDatabaseMissing('sessions', ['user_id' => $this->manager->id]);
        $this->assertGuest();
        $this->assertTrue($other->fresh()->manage_ai);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'revoke']);
    }

    public function test_last_manager_cannot_be_revoked_and_settings_cannot_change_protected_account(): void
    {
        $this->actingAsPrime($this->manager)->delete('/settings/ai/managers/'.$this->manager->id, [
            'current_password' => 'password',
        ])->assertSessionHasErrors();
        $this->assertTrue($this->manager->fresh()->manage_ai);

        foreach ([
            fn () => $this->patch('/settings/users/'.$this->manager->id, ['name' => 'Changed', 'username' => 'manager', 'role' => 'operator', 'is_active' => 1]),
            fn () => $this->patch('/settings/users/'.$this->manager->id.'/reset-password', ['new_password' => 'new-password', 'new_password_confirmation' => 'new-password']),
            fn () => $this->patch('/settings/users/'.$this->manager->id.'/nonaktifkan'),
            fn () => $this->patch('/settings/users/'.$this->manager->id.'/aktifkan'),
            fn () => $this->delete('/settings/users/'.$this->manager->id),
        ] as $mutation) {
            $mutation()->assertSessionHasErrors();
        }
        $this->assertTrue($this->manager->fresh()->manage_ai);
    }

    public function test_user_settings_requests_cannot_assign_manage_ai_and_ordinary_admin_management_still_works(): void
    {
        $this->actingAsPrime($this->admin)->postJson('/settings/users', [
            'name' => 'New Admin', 'username' => 'new-admin',
            'role' => 'admin', 'is_active' => 1, 'manage_ai' => true,
        ])->assertCreated();
        $this->assertFalse(User::query()->where('username', 'new-admin')->firstOrFail()->manage_ai);

        $this->actingAsPrime($this->admin)->put('/settings/users/'.$this->manager->id, [
            'name' => 'Manager updated', 'username' => 'manager-new', 'role' => 'admin', 'is_active' => 1,
        ])->assertSessionHasErrors('user');

        $this->assertSame('manager', $this->manager->fresh()->username);

        $this->actingAsPrime($this->admin)->put('/settings/users/'.$this->manager->id, [
            'name' => 'Manager display name updated', 'username' => 'manager', 'role' => 'admin', 'is_active' => 1,
        ])->assertRedirect();

        $this->assertSame('Manager display name updated', $this->manager->fresh()->name);
    }

    public function test_user_setting_lists_ai_status_and_manager_flag_for_every_admin(): void
    {
        // Urutan daftar per nama: manager, operator, ordinary-admin
        // (orderBy name pada controller).
        $this->actingAsPrime($this->admin)->get('/settings/users')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Settings/Users/Index')
                // Admin biasa tetap melihat status Kelola AI seluruh
                // akun tanpa memperoleh hak mengubahnya.
                ->where('canManageAi', false)
                ->where('users.data.0.username', 'manager')
                ->where('users.data.0.manage_ai', true)
                ->where('users.data.1.username', 'operator')
                ->where('users.data.1.manage_ai', false)
                ->where('users.data.2.username', 'ordinary-admin')
                ->where('users.data.2.manage_ai', false));

        $this->actingAsPrime($this->manager)->get('/settings/users')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Settings/Users/Index')
                ->where('canManageAi', true));
    }

    public function test_demoting_manager_without_manage_ai_field_still_requires_manager_permission_and_password(): void
    {
        $other = $this->makeUser('demote-target', 'admin', true, true);

        // Arrange: revoke tersirat melalui penurunan role tanpa mengirim
        // field manage_ai sama sekali; Admin biasa tetap tidak boleh.
        $this->actingAsPrime($this->admin)->put('/settings/users/'.$other->id, [
            'name' => 'demote-target', 'username' => 'demote-target', 'role' => 'operator', 'is_active' => 1,
        ])->assertSessionHasErrors('manage_ai');
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$other->id, [
            'name' => 'demote-target', 'username' => 'demote-target', 'role' => 'operator', 'is_active' => 1,
        ])->assertSessionHasErrors('current_password');
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$other->id, [
            'name' => 'demote-target', 'username' => 'demote-target', 'role' => 'operator', 'is_active' => 1,
            'current_password' => 'wrong',
        ])->assertSessionHasErrors('current_password');

        // Assert: tidak ada penurunan role, revoke, maupun audit revoke.
        $fresh = $other->fresh();
        $this->assertSame('admin', $fresh->role);
        $this->assertTrue($fresh->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'revoke']);
    }

    public function test_ordinary_admin_cannot_explicitly_change_ai_capability_for_self_or_others(): void
    {
        $target = $this->makeUser('cap-target', 'admin');

        // Arrange: Admin biasa mengirim perubahan kapabilitas eksplisit
        // kepada dirinya sendiri maupun Admin lain.
        $this->actingAsPrime($this->admin)->put('/settings/users/'.$this->admin->id, [
            'name' => 'ordinary-admin', 'username' => 'ordinary-admin', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => true, 'current_password' => 'password',
        ])->assertSessionHasErrors('manage_ai');
        $this->actingAsPrime($this->admin)->put('/settings/users/'.$target->id, [
            'name' => 'Renamed Target', 'username' => 'cap-target', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => true, 'current_password' => 'password',
        ])->assertSessionHasErrors('manage_ai');

        // Assert: penolakan tidak menulis perubahan akun maupun audit grant.
        $this->assertFalse($this->admin->fresh()->manage_ai);
        $this->assertFalse($target->fresh()->manage_ai);
        $this->assertSame('cap-target', $target->fresh()->name);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'grant']);
    }

    public function test_user_setting_omitting_manage_ai_or_sending_unchanged_value_needs_no_reauthentication(): void
    {
        $target = $this->makeUser('plain-target', 'admin');

        // Arrange: edit akun tanpa field manage_ai sama sekali (jalur
        // payload lama) dan edit dengan nilai yang tidak berubah.
        $this->actingAsPrime($this->admin)->put('/settings/users/'.$target->id, [
            'name' => 'Plain Renamed', 'username' => 'plain-target', 'role' => 'admin', 'is_active' => 1,
        ])->assertRedirect('/settings/users');
        $this->actingAsPrime($this->admin)->put('/settings/users/'.$target->id, [
            'name' => 'Plain Renamed Again', 'username' => 'plain-target', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => false,
        ])->assertRedirect('/settings/users');

        // Assert: akun berubah normal dan tidak ada audit grant/revoke.
        $this->assertSame('Plain Renamed Again', $target->fresh()->name);
        $this->assertFalse($target->fresh()->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'grant']);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'revoke']);
    }

    public function test_manager_grant_via_user_setting_requires_password_and_is_atomic_with_account_change(): void
    {
        $target = $this->makeUser('grant-target', 'admin');
        $this->insertSessions($target, ['grant-s1']);

        $base = [
            'username' => 'grant-target', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => true,
        ];

        // Arrange: password hilang dan password salah harus menolak grant
        // sekaligus membatalkan perubahan nama yang menyertainya.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$target->id, [
            ...$base, 'name' => 'Should Not Persist',
        ])->assertSessionHasErrors('current_password');
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$target->id, [
            ...$base, 'name' => 'Should Not Persist', 'current_password' => 'wrong',
        ])->assertSessionHasErrors('current_password');
        $this->assertSame('grant-target', $target->fresh()->name);
        $this->assertFalse($target->fresh()->manage_ai);
        $this->assertDatabaseHas('sessions', ['id' => 'grant-s1']);

        // Act: grant dengan password benar bersamaan perubahan nama.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$target->id, [
            ...$base, 'name' => 'Grant Renamed', 'current_password' => 'password',
        ])->assertRedirect('/settings/users')
            ->assertSessionHas('flash_success', 'Data user berhasil diperbarui.');

        // Assert: akun dan kapabilitas berubah bersama-sama, session lama
        // target dicabut, dan hanya satu audit grant yang tertulis.
        $fresh = $target->fresh();
        $this->assertSame('Grant Renamed', $fresh->name);
        $this->assertTrue($fresh->manage_ai);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertSame(1, DB::table('user_activity_logs')
            ->where('module_name', 'ai_manager')->where('action', 'grant')->count());
        $this->assertSame(1, DB::table('user_activity_logs')
            ->where('module_name', 'pengaturan_user')->where('action', 'update')->count());
    }

    public function test_manager_revoke_via_user_setting_revokes_sessions_and_keeps_single_audit(): void
    {
        $other = $this->makeUser('second-manager', 'admin', true, true);
        $this->insertSessions($other, ['revoke-s1']);

        $this->actingAsPrime($this->manager)->put('/settings/users/'.$other->id, [
            'name' => 'second-manager', 'username' => 'second-manager', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => false, 'current_password' => 'password',
        ])->assertRedirect('/settings/users');

        $this->assertFalse($other->fresh()->manage_ai);
        $this->assertDatabaseMissing('sessions', ['user_id' => $other->id]);
        $this->assertSame(1, DB::table('user_activity_logs')
            ->where('module_name', 'ai_manager')->where('action', 'revoke')->where('record_id', $other->id)->count());
        $this->assertTrue($this->manager->fresh()->manage_ai);
    }

    public function test_last_ai_manager_cannot_be_disabled_through_user_setting(): void
    {
        // Arrange: satu-satunya Pengelola AI aktif mencoba menonaktifkan
        // dirinya melalui Pengaturan User dengan revoke eksplisit.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$this->manager->id, [
            'name' => 'manager', 'username' => 'manager', 'role' => 'admin', 'is_active' => 0,
            'manage_ai' => false, 'current_password' => 'password',
        ])->assertSessionHasErrors('user');

        // Assert: seluruh perubahan dibatalkan (atomic rollback), akun
        // tetap aktif dan tetap menjadi Pengelola AI terakhir.
        $fresh = $this->manager->fresh();
        $this->assertTrue($fresh->is_active);
        $this->assertTrue($fresh->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'revoke']);
    }

    public function test_operator_never_gains_ai_capability_through_user_setting(): void
    {
        // Arrange: Pengelola AI meminta grant kepada Operator melalui
        // Pengaturan User yang diikuti role yang tetap Operator.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$this->operator->id, [
            'name' => 'operator', 'username' => 'operator', 'role' => 'operator', 'is_active' => 1,
            'manage_ai' => true, 'current_password' => 'password',
        ])->assertSessionHasErrors('manage_ai');

        $this->assertFalse($this->operator->fresh()->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'grant']);
    }

    public function test_demoted_manager_loses_ai_capability_with_existing_lifecycle_guards(): void
    {
        $other = $this->makeUser('remaining-manager', 'admin', true, true);

        // Arrange: Pengelola AI lain tetap ada, sehingga penurunan role
        // Pengelola AI ini tidak melanggar perlindungan terakhir.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$other->id, [
            'name' => 'remaining-manager', 'username' => 'remaining-manager', 'role' => 'operator', 'is_active' => 1,
            'manage_ai' => false, 'current_password' => 'password',
        ])->assertRedirect('/settings/users');

        $fresh = $other->fresh();
        $this->assertSame('operator', $fresh->role);
        $this->assertFalse($fresh->manage_ai);
        $this->assertFalse($fresh->can('manage_ai'));
        $this->assertSame(1, DB::table('user_activity_logs')
            ->where('module_name', 'ai_manager')->where('action', 'revoke')->where('record_id', $other->id)->count());
    }

    public function test_ordinary_admin_cannot_revoke_manager_through_user_setting(): void
    {
        $other = $this->makeUser('protected-manager', 'admin', true, true);

        // Arrange: Admin biasa mencoba revoke eksplisit dengan maupun
        // tanpa password; keduanya harus ditolak tanpa perubahan.
        $this->actingAsPrime($this->admin)->put('/settings/users/'.$other->id, [
            'name' => 'protected-manager', 'username' => 'protected-manager', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => false, 'current_password' => 'password',
        ])->assertSessionHasErrors('manage_ai');
        $this->actingAsPrime($this->admin)->put('/settings/users/'.$other->id, [
            'name' => 'protected-manager', 'username' => 'protected-manager', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => false,
        ])->assertSessionHasErrors('manage_ai');

        // Assert: kapabilitas dan audit revoke tidak berubah.
        $this->assertTrue($other->fresh()->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'revoke']);
    }

    public function test_grant_bundled_with_deactivation_rolls_back_through_user_setting(): void
    {
        $target = $this->makeUser('grant-deactivate-target', 'admin');

        // Arrange: grant disatukan dengan penonaktifan target; service
        // grant menolak Admin nonaktif sehingga perubahan dibatalkan.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$target->id, [
            'name' => 'grant-deactivate-target', 'username' => 'grant-deactivate-target', 'role' => 'admin', 'is_active' => 0,
            'manage_ai' => true, 'current_password' => 'password',
        ])->assertSessionHasErrors('user');

        // Assert: rollback penuh — tetap aktif, tanpa kapabilitas, tanpa audit.
        $fresh = $target->fresh();
        $this->assertTrue($fresh->is_active);
        $this->assertFalse($fresh->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'grant']);
    }

    public function test_self_revoke_through_user_setting_logs_out_but_name_only_edit_keeps_session(): void
    {
        $other = $this->makeUser('remaining-manager-2', 'admin', true, true);

        // Arrange: edit nama sendiri tanpa perubahan kapabilitas tidak
        // boleh mengakhiri sesi Pengelola AI.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$this->manager->id, [
            'name' => 'Manager Renamed', 'username' => 'manager', 'role' => 'admin', 'is_active' => 1,
        ])->assertRedirect('/settings/users');
        $this->assertAuthenticatedAs($this->manager);

        // Act: revoke diri sendiri melalui Pengaturan User.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$this->manager->id, [
            'name' => 'Manager Renamed', 'username' => 'manager', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => false, 'current_password' => 'password',
        ])->assertRedirect(route('login'));

        // Assert: sesi berakhir, kapabilitas hilang, Pengelola AI lain utuh.
        $this->assertGuest();
        $this->assertFalse($this->manager->fresh()->manage_ai);
        $this->assertTrue($other->fresh()->manage_ai);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'revoke', 'record_id' => $this->manager->id]);
    }

    public function test_array_session_driver_grant_through_user_setting_rolls_back(): void
    {
        $target = $this->makeUser('array-driver-target', 'admin');
        config(['session.driver' => 'array']);
        app('session')->forgetDrivers();

        // Arrange: driver session bukan database membuat jalur kapabilitas
        // fail-closed; perubahan nama yang menyertai ikut dibatalkan.
        $this->actingAsPrime($this->manager)->put('/settings/users/'.$target->id, [
            'name' => 'Should Not Persist', 'username' => 'array-driver-target', 'role' => 'admin', 'is_active' => 1,
            'manage_ai' => true, 'current_password' => 'password',
        ])->assertSessionHasErrors('session');

        $fresh = $target->fresh();
        $this->assertSame('array-driver-target', $fresh->name);
        $this->assertFalse($fresh->manage_ai);
        $this->assertDatabaseMissing('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'grant']);
    }

    public function test_recovery_command_validates_identifier_target_and_confirmation_then_grants_and_revokes_sessions(): void
    {
        $target = $this->makeUser('recovery-target', 'admin');
        $inactiveAdmin = $this->makeUser('inactive-admin', 'admin', false);
        $this->insertSessions($target, ['r1', 'r2']);
        $this->artisan('ai:bootstrap-manager')->assertExitCode(1);
        $this->artisan('ai:bootstrap-manager', ['user' => 'missing-user'])->assertExitCode(1);
        $this->artisan('ai:bootstrap-manager', ['user' => $this->operator->username])->assertExitCode(1);
        $this->artisan('ai:bootstrap-manager', ['user' => $inactiveAdmin->username])->assertExitCode(1);
        $this->artisan('ai:bootstrap-manager', ['user' => $this->admin->username])->expectsConfirmation('Grant AI management access to this user?', 'no')->assertExitCode(1);
        $this->artisan('ai:bootstrap-manager', ['user' => $target->username])->expectsConfirmation('Grant AI management access to this user?', 'yes')->assertExitCode(0);

        $this->assertTrue($target->fresh()->manage_ai);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertDatabaseHas('user_activity_logs', ['module_name' => 'ai_manager', 'action' => 'recovery_grant']);
        $this->assertAuditRowExcludesSecrets('recovery_grant', $target->id, ['r1', 'r2']);
    }

    /**
     * @param  list<string>  $sessionIds
     */
    private function assertAuditRowExcludesSecrets(string $action, int $targetId, array $sessionIds): void
    {
        $log = DB::table('user_activity_logs')->where('module_name', 'ai_manager')->where('action', $action)->first();
        $this->assertNotNull($log);
        $this->assertSame($targetId, (int) $log->record_id);
        $this->assertNotNull($log->created_at);
        $serialized = json_encode($log, JSON_THROW_ON_ERROR);
        foreach (['password', 'safe-test-payload', ...$sessionIds] as $secret) {
            $this->assertStringNotContainsString($secret, strtolower($serialized));
        }
    }

    private function makeUser(string $username, string $role, bool $active = true, bool $manager = false): User
    {
        $user = User::query()->create([
            'name' => $username,
            'username' => $username,
            'password' => Hash::make('password'),
            'role' => $role,
            'is_active' => $active,
        ]);
        $user->forceFill(['manage_ai' => $manager])->save();

        return $user;
    }

    /** @param list<string> $ids */
    private function insertSessions(User $user, array $ids): void
    {
        foreach ($ids as $id) {
            DB::table('sessions')->insert([
                'id' => $id,
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'test',
                'payload' => 'safe-test-payload',
                'last_activity' => now()->timestamp,
            ]);
        }
    }
}
