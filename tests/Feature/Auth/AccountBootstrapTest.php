<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\UserActivityLog;
use App\Rules\AccountPassword;
use App\Services\Auth\TemporaryPasswordIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

/**
 * Regression terarah untuk fondasi account lifecycle B1.
 *
 * Cakupan: password policy, penerbitan temporary password, bootstrap Admin
 * pertama, penolakan bootstrap ganda termasuk user soft-deleted, dan
 * pemastian credential tidak pernah masuk output command maupun Activity Log.
 */
class AccountBootstrapTest extends TestCase
{
    use RefreshDatabase;

    private const PERMANENT_PASSWORD = 'RahasiaPanjangSekali';

    public function test_password_policy_requires_minimum_eight_characters_without_character_mix(): void
    {
        // Password 7 karakter ditolak, sedangkan 8 karakter huruf kecil semua
        // diterima karena tidak ada kewajiban kombinasi karakter.
        $this->assertFalse($this->passwordPasses('operator.satu', 'abcdefg'));
        $this->assertTrue($this->passwordPasses('operator.satu', 'abcdefgh'));
    }

    public function test_password_policy_rejects_common_password_case_insensitively(): void
    {
        $this->assertFalse($this->passwordPasses('operator.satu', 'password123'));
        $this->assertFalse($this->passwordPasses('operator.satu', 'PassWord123'));
        $this->assertTrue($this->passwordPasses('operator.satu', 'kopi-pagi-2026'));
    }

    public function test_password_policy_rejects_password_equal_to_username_case_insensitively(): void
    {
        // Perbandingan hanya untuk validasi; password tidak dinormalisasi.
        $this->assertFalse($this->passwordPasses('Admin.Mesin', 'admin.mesin'));
        $this->assertTrue($this->passwordPasses('Admin.Mesin', 'Admin.Mesin!2026'));
    }

    public function test_temporary_password_issuer_persists_lifecycle_and_returns_twelve_characters(): void
    {
        $this->freezeSecond();

        $user = User::factory()->create([
            'username' => 'operator.baru',
            'password' => Hash::make('password-lama-operator'),
            'is_active' => true,
        ]);
        $user->forceFill(['remember_token' => 'token-lama'])->save();

        $plaintext = app(TemporaryPasswordIssuer::class)->issue($user);
        $fresh = $user->fresh();

        $this->assertSame(12, mb_strlen($plaintext));
        $this->assertTrue(Hash::check($plaintext, $fresh->password));
        $this->assertFalse(Hash::check('password-lama-operator', $fresh->password));
        $this->assertTrue($fresh->must_change_password);
        $this->assertTrue($fresh->temporary_password_expires_at->equalTo(now()->addHours(24)));
        $this->assertNull($fresh->remember_token);
    }

    public function test_temporary_password_is_never_stored_in_plaintext(): void
    {
        $user = User::factory()->create(['username' => 'operator.plain']);

        $plaintext = app(TemporaryPasswordIssuer::class)->issue($user);
        $storedPassword = DB::table('users')->where('id', $user->id)->value('password');

        $this->assertNotSame($plaintext, $storedPassword);
        $this->assertTrue(Hash::isHashed((string) $storedPassword));
    }

    public function test_failed_issuance_does_not_expose_the_hash_in_the_exception(): void
    {
        User::factory()->create(['username' => 'operator.duplicate']);
        $duplicate = new User([
            'name' => 'Duplikat',
            'username' => 'operator.duplicate',
            'role' => 'operator',
            'is_active' => true,
        ]);

        try {
            app(TemporaryPasswordIssuer::class)->issue($duplicate);
            $this->fail('Penyimpanan username duplikat seharusnya gagal.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Gagal menyimpan password sementara.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('$2y$', (string) $exception);
        }
    }

    public function test_bootstrap_creates_first_admin_with_hashed_password_and_system_audit(): void
    {
        $this->artisan('prime:admin:bootstrap')
            ->expectsQuestion('Username Admin pertama:', 'admin.pertama')
            ->expectsQuestion('Nama Admin pertama:', 'Admin Pertama')
            ->expectsQuestion('Password Admin:', self::PERMANENT_PASSWORD)
            ->expectsQuestion('Konfirmasi password Admin:', self::PERMANENT_PASSWORD)
            ->expectsOutputToContain('Admin pertama dibuat')
            ->doesntExpectOutputToContain(self::PERMANENT_PASSWORD)
            ->assertExitCode(0);

        $admin = User::query()->where('username', 'admin.pertama')->firstOrFail();

        $this->assertSame('admin', $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Hash::check(self::PERMANENT_PASSWORD, $admin->password));

        $log = UserActivityLog::query()
            ->where('module_name', 'pengaturan_user')
            ->where('action', 'bootstrap')
            ->firstOrFail();

        // Actor CLI dicatat sebagai system, bukan Admin lain yang dipalsukan.
        $this->assertSame('system', $log->actor_type);
        $this->assertSame($admin->id, $log->record_id);
        $this->assertStringNotContainsString(self::PERMANENT_PASSWORD, (string) json_encode($log->getAttributes()));
    }

    public function test_bootstrap_is_rejected_when_a_user_already_exists(): void
    {
        User::factory()->create(['username' => 'admin.lama']);

        $this->artisan('prime:admin:bootstrap')->assertExitCode(1);

        $this->assertSame(1, User::withTrashed()->count());
        $this->assertDatabaseMissing('users', ['username' => 'admin.pertama']);
    }

    public function test_bootstrap_is_rejected_when_only_a_soft_deleted_user_exists(): void
    {
        // User soft-deleted tetap membuktikan database bukan database baru.
        User::factory()->create(['username' => 'admin.dihapus'])->delete();

        $this->artisan('prime:admin:bootstrap')->assertExitCode(1);

        $this->assertSame(0, User::query()->count());
        $this->assertSame(1, User::withTrashed()->count());
    }

    public function test_bootstrap_second_run_cannot_create_another_admin(): void
    {
        $this->artisan('prime:admin:bootstrap')
            ->expectsQuestion('Username Admin pertama:', 'admin.pertama')
            ->expectsQuestion('Nama Admin pertama:', 'Admin Pertama')
            ->expectsQuestion('Password Admin:', self::PERMANENT_PASSWORD)
            ->expectsQuestion('Konfirmasi password Admin:', self::PERMANENT_PASSWORD)
            ->assertExitCode(0);

        $this->artisan('prime:admin:bootstrap')->assertExitCode(1);

        $this->assertSame(1, User::withTrashed()->count());
        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'pengaturan_user',
            'action' => 'bootstrap',
        ]);
    }

    public function test_bootstrap_rejects_password_below_policy_or_mismatched_confirmation(): void
    {
        $this->artisan('prime:admin:bootstrap')
            ->expectsQuestion('Username Admin pertama:', 'admin.pertama')
            ->expectsQuestion('Nama Admin pertama:', 'Admin Pertama')
            ->expectsQuestion('Password Admin:', 'pendek7')
            ->expectsQuestion('Konfirmasi password Admin:', 'pendek7')
            ->assertExitCode(1);

        $this->artisan('prime:admin:bootstrap')
            ->expectsQuestion('Username Admin pertama:', 'admin.pertama')
            ->expectsQuestion('Nama Admin pertama:', 'Admin Pertama')
            ->expectsQuestion('Password Admin:', self::PERMANENT_PASSWORD)
            ->expectsQuestion('Konfirmasi password Admin:', 'KonfirmasiBerbeda123')
            ->assertExitCode(1);

        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_temporary_password_cannot_authenticate_at_or_after_expiry(): void
    {
        $this->freezeSecond();

        foreach (['expired' => now()->subSecond(), 'boundary' => now(), 'missing' => null] as $case => $expiry) {
            $user = User::factory()->create([
                'username' => 'temporary.'.$case,
                'password' => 'SandiSementara123',
                'role' => 'operator',
                'is_active' => true,
            ]);
            $user->forceFill([
                'must_change_password' => true,
                'temporary_password_expires_at' => $expiry,
            ])->save();

            $this->from('/login')->post('/login', [
                'username' => $user->username,
                'password' => 'SandiSementara123',
            ])->assertSessionHasErrors(['username' => 'Username atau password tidak valid.']);
            $this->assertGuest();
        }

        $valid = User::factory()->create([
            'username' => 'temporary.valid',
            'password' => 'SandiSementara123',
            'role' => 'operator',
            'is_active' => true,
        ]);
        $valid->forceFill([
            'must_change_password' => true,
            'temporary_password_expires_at' => now()->addSecond(),
        ])->save();

        // Akun temporary valid diarahkan ke halaman ganti password B2,
        // bukan tujuan bisnis.
        $this->post('/login', [
            'username' => $valid->username,
            'password' => 'SandiSementara123',
        ])->assertRedirect('/account/change-password');
        $this->assertAuthenticatedAs($valid);
        $this->get('/machine-access')->assertForbidden();
    }

    /**
     * Menjalankan kombinasi policy permanen yang sama dengan pemanggil.
     */
    private function passwordPasses(string $username, string $password): bool
    {
        return Validator::make(
            ['password' => $password],
            ['password' => [Password::min(8), new AccountPassword($username)]],
        )->passes();
    }
}
