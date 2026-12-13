<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Regression B2 untuk recovery Admin melalui Artisan.
 *
 * Recovery hanya menerima Admin aktif yang tidak soft-deleted, meminta
 * password baru melalui hidden prompt, membersihkan lifecycle password
 * sementara, mencabut seluruh session lama, dan mencatat event system
 * tanpa credential.
 */
class AdminRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'RecoveryPasswordBaru123';

    public function test_active_admin_can_be_recovered_and_old_session_loses_access(): void
    {
        $admin = $this->makeAdmin('admin.recovery', 'password-lama-recovery');
        $session = $this->loginAs($admin, 'password-lama-recovery');

        // Logout agar guard kosong seperti proses CLI produksi sehingga
        // Activity Log mencatat actor system, bukan user yang masih login.
        $this->flushAuth();

        $this->artisan('prime:admin:recover', ['user' => 'admin.recovery'])
            ->expectsConfirmation('Pulihkan akses Admin ini dan cabut seluruh session lamanya?', 'yes')
            ->expectsQuestion('Password baru Admin:', self::NEW_PASSWORD)
            ->expectsQuestion('Konfirmasi password baru Admin:', self::NEW_PASSWORD)
            ->doesntExpectOutputToContain(self::NEW_PASSWORD)
            ->assertExitCode(0);

        $fresh = $admin->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $fresh->password));
        $this->assertFalse(Hash::check('password-lama-recovery', (string) $fresh->password));
        $this->assertFalse($fresh->must_change_password);
        $this->assertNull($fresh->temporary_password_expires_at);
        $this->assertGreaterThan(0, (int) $fresh->auth_session_version);
        $this->assertNull($fresh->remember_token);

        // Session lama target kehilangan akses pada protected request berikutnya.
        // User dimuat ulang dari database agar snapshot lama dibandingkan
        // dengan versi terbaru, bukan instance lama di memori.
        $this->flushAuth();
        $this->be(User::query()->findOrFail($admin->id));
        $this->withSession($session);

        $log = UserActivityLog::query()
            ->where('module_name', 'pengaturan_user')
            ->where('action', 'recover')
            ->where('record_id', $admin->id)
            ->firstOrFail();
        $this->assertSame('system', $log->actor_type);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, (string) json_encode($log->getAttributes()));

        // Password lama tidak lagi berlaku, password baru dapat login.
        $this->flushAuth();
        $this->from('/login')->post('/login', [
            'username' => 'admin.recovery',
            'password' => 'password-lama-recovery',
        ])->assertSessionHasErrors(['username' => 'Username atau password tidak valid.']);
        $this->post('/login', [
            'username' => 'admin.recovery',
            'password' => self::NEW_PASSWORD,
        ])->assertRedirect('/dashboard');
    }

    public function test_recovery_rejects_operator_inactive_and_soft_deleted_admins(): void
    {
        $operator = $this->makeUser('operator.recovery', 'operator', true);
        $inactiveAdmin = $this->makeUser('admin.nonaktif.recovery', 'admin', false);
        $deletedAdmin = $this->makeUser('admin.hapus.recovery', 'admin', true);
        $deletedAdmin->delete();

        $this->artisan('prime:admin:recover', ['user' => 'operator.recovery'])->assertExitCode(1);
        $this->artisan('prime:admin:recover', ['user' => 'admin.nonaktif.recovery'])->assertExitCode(1);
        $this->artisan('prime:admin:recover', ['user' => 'admin.hapus.recovery'])->assertExitCode(1);
        $this->artisan('prime:admin:recover', ['user' => 'tidakada.recovery'])->assertExitCode(1);

        $this->assertTrue(Hash::check('password', (string) $operator->fresh()->password));
        $this->assertDatabaseMissing('user_activity_logs', ['action' => 'recover']);
    }

    public function test_recovery_rejects_weak_password_and_mismatched_confirmation(): void
    {
        $admin = $this->makeAdmin('admin.lemah.recovery', 'password-lama-recovery');

        $this->artisan('prime:admin:recover', ['user' => 'admin.lemah.recovery'])
            ->expectsConfirmation('Pulihkan akses Admin ini dan cabut seluruh session lamanya?', 'yes')
            ->expectsQuestion('Password baru Admin:', 'pendek7')
            ->expectsQuestion('Konfirmasi password baru Admin:', 'pendek7')
            ->assertExitCode(1);

        $this->artisan('prime:admin:recover', ['user' => 'admin.lemah.recovery'])
            ->expectsConfirmation('Pulihkan akses Admin ini dan cabut seluruh session lamanya?', 'yes')
            ->expectsQuestion('Password baru Admin:', self::NEW_PASSWORD)
            ->expectsQuestion('Konfirmasi password baru Admin:', 'KonfirmasiBerbeda123')
            ->assertExitCode(1);

        $this->assertTrue(Hash::check('password-lama-recovery', (string) $admin->fresh()->password));
    }

    public function test_recovery_cancellation_leaves_password_unchanged(): void
    {
        $admin = $this->makeAdmin('admin.batal.recovery', 'password-lama-recovery');

        $this->artisan('prime:admin:recover', ['user' => 'admin.batal.recovery'])
            ->expectsConfirmation('Pulihkan akses Admin ini dan cabut seluruh session lamanya?', 'no')
            ->assertExitCode(1);

        $this->assertTrue(Hash::check('password-lama-recovery', (string) $admin->fresh()->password));
        $this->assertSame(0, (int) $admin->fresh()->auth_session_version);
    }

    private function makeAdmin(string $username, string $password): User
    {
        return $this->makeUser($username, 'admin', true, $password);
    }

    private function makeUser(string $username, string $role, bool $isActive, string $password = 'password'): User
    {
        return User::query()->create([
            'name' => ucwords(str_replace('.', ' ', $username)),
            'username' => $username,
            'password' => Hash::make($password),
            'role' => $role,
            'is_active' => $isActive,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function loginAs(User $admin, string $password): array
    {
        $this->post('/login', [
            'username' => $admin->username,
            'password' => $password,
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($admin);

        return Session::all();
    }

    private function flushAuth(): void
    {
        auth()->logout();
        $this->flushSession();
    }
}
