<?php

namespace Tests\Feature\Auth;

use App\Models\Location;
use App\Models\Machine;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmExecution;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regression B2 untuk pencabutan session lama.
 *
 * Dua session independen akun target dibuat melalui login nyata. Setelah
 * reset, deactivate, perubahan role, atau deletion, session lama harus
 * kehilangan akses pada protected request berikutnya, sedangkan session
 * akun lain dan login baru tetap sah. Pemeriksaan memakai request nyata,
 * bukan hanya actingAs().
 */
class AccountSessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin.revocation', 'admin', 'admin-password-kuat');
        $this->operator = $this->makeUser('operator.revocation', 'operator', 'operator-password-kuat');
    }

    public function test_reset_revokes_two_independent_sessions_and_new_login_still_works(): void
    {
        $otherOperator = $this->makeUser('operator.lain.revocation', 'operator', 'operator-password-kuat');
        $firstSession = $this->loginAs($this->operator);
        $secondSession = $this->loginAs($this->operator);
        $otherSession = $this->loginAs($otherOperator);

        $reset = $this->actingAs($this->admin)
            ->withSession(['auth_session_version' => (int) $this->admin->fresh()->auth_session_version])
            ->patchJson("/settings/users/{$this->operator->id}/reset-password", ['admin_password' => 'admin-password-kuat']);
        $reset->assertCreated();
        $temporaryPassword = $reset->json('temporary_password');
        $this->assertIsString($temporaryPassword);
        $this->assertNotSame('', $temporaryPassword);

        $this->restoreSession($firstSession, $this->operator);
        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();

        $this->restoreSession($secondSession, $this->operator);
        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();

        // Session akun lain tidak terdampak oleh reset akun ini.
        $this->restoreSession($otherSession, $otherOperator);
        $this->get('/machine-access')->assertOk();
        $this->flushAuth();

        // Login baru dengan password sementara hasil reset diarahkan ke
        // halaman ganti password dan flag lifecycle tetap terpasang.
        $this->post('/login', [
            'username' => $this->operator->username,
            'password' => $temporaryPassword,
        ])->assertRedirect('/account/change-password');
        $this->assertAuthenticatedAs($this->operator);
        $fresh = $this->operator->fresh();
        $this->assertTrue($fresh->must_change_password);
        $this->assertNotNull($fresh->temporary_password_expires_at);
    }

    public function test_deactivate_revokes_session_and_reactivate_does_not_revive_it(): void
    {
        $session = $this->loginAs($this->operator);
        $this->loginAsAdmin();

        $this->patch("/settings/users/{$this->operator->id}/nonaktifkan")
            ->assertRedirect('/settings/users');

        $this->restoreSession($session, $this->operator);
        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();

        $this->loginAsAdmin();
        $this->patch("/settings/users/{$this->operator->id}/aktifkan")
            ->assertRedirect('/settings/users');

        // Session lama tidak boleh hidup kembali hanya karena akun aktif lagi.
        $this->restoreSession($session, $this->operator);
        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();

        // Login baru tetap berhasil setelah aktivasi.
        $this->flushAuth();
        $this->post('/login', [
            'username' => $this->operator->username,
            'password' => 'operator-password-kuat',
        ])->assertRedirect('/machine-access');
        $this->assertAuthenticatedAs($this->operator);
    }

    public function test_session_created_by_password_change_is_revoked_by_later_deactivation(): void
    {
        // Rantai sequential yang sebelumnya belum tertutup oleh test mana pun:
        // login password sementara -> ganti password -> session baru -> Admin
        // deactivate -> session baru yang sama harus ditolak. Session akun
        // kontrol membuktikan penolakan hanya berlaku untuk akun target.
        $otherOperator = $this->makeUser('operator.kontrol.revocation', 'operator', 'operator-password-kuat');
        $controlSession = $this->loginAs($otherOperator);

        $temporaryOperator = $this->makeTemporaryUser('operator.temporary.revocation', now()->addHours(24));
        $this->flushAuth();
        $this->post('/login', [
            'username' => $temporaryOperator->username,
            'password' => 'SandiSementara123',
        ])->assertRedirect('/account/change-password');

        $this->post('/account/change-password', [
            'current_password' => 'SandiSementara123',
            'password' => 'PasswordBaruKuat123',
            'password_confirmation' => 'PasswordBaruKuat123',
        ])->assertRedirect('/machine-access');
        $changedSession = session()->all();
        $this->assertSame(1, $changedSession['auth_session_version'] ?? null);

        $this->restoreSession($changedSession, $temporaryOperator);
        $this->get('/machine-access')->assertOk();

        $this->loginAsAdmin();
        $this->patch("/settings/users/{$temporaryOperator->id}/nonaktifkan")
            ->assertRedirect('/settings/users');

        $this->restoreSession($changedSession, $temporaryOperator);
        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();

        $this->restoreSession($changedSession, $temporaryOperator);
        $this->getJson('/calendar/events')->assertUnauthorized();
        $this->assertGuest();

        $this->restoreSession($controlSession, $otherOperator);
        $this->get('/machine-access')->assertOk();
        $this->flushAuth();
    }

    public function test_role_demotion_revokes_old_session(): void
    {
        $targetAdmin = $this->makeUser('admin.diturunkan', 'admin', 'target-admin-password');
        $session = $this->loginAs($targetAdmin);
        $this->loginAsAdmin();

        $this->put("/settings/users/{$targetAdmin->id}", [
            'name' => $targetAdmin->name,
            'username' => $targetAdmin->username,
            'role' => 'operator',
            'is_active' => '1',
        ])->assertRedirect('/settings/users');

        $this->restoreSession($session, $targetAdmin);
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();

        $this->flushAuth();
        $this->post('/login', [
            'username' => $targetAdmin->username,
            'password' => 'target-admin-password',
        ])->assertRedirect('/machine-access');
    }

    public function test_session_without_snapshot_and_stale_remember_cookie_are_denied(): void
    {
        // Session yang dibangun tanpa snapshot versi login harus ditolak,
        // termasuk jalur yang pada aplikasi nyata dapat berasal dari
        // recaller cookie lama.
        $this->be($this->operator);
        $this->withSession([]);
        session()->forget('auth_session_version');

        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();

        $this->flushAuth();
        $this->be($this->operator);
        $this->withSession(['auth_session_version' => (int) $this->operator->auth_session_version + 99]);

        $this->get('/machine-access')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_json_request_after_revocation_returns_401_instead_of_html_redirect(): void
    {
        $session = $this->loginAs($this->operator);
        $this->loginAsAdmin();

        $this->patch("/settings/users/{$this->operator->id}/nonaktifkan")
            ->assertRedirect('/settings/users');

        $this->restoreSession($session, $this->operator);
        $this->getJson('/calendar/events')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_operator_absolute_timeout_is_not_extended_by_password_change(): void
    {
        $operator = $this->makeTemporaryUser('operator.absolute', now()->subMinutes(30)->addHours(24));

        $startedAt = now()->subMinutes(470)->toIso8601String();

        $this->be($operator);
        $this->withSession([
            'auth_session_version' => (int) $operator->auth_session_version,
            'operator_session_started_at' => $startedAt,
        ]);

        $this->post('/account/change-password', [
            'current_password' => 'SandiSementara123',
            'password' => 'PasswordBaruKuat123',
            'password_confirmation' => 'PasswordBaruKuat123',
        ])->assertRedirect('/machine-access');

        $this->assertSame($startedAt, session('operator_session_started_at'));

        // Setelah total 480 menit sejak login awal, session Operator habis.
        $this->travelTo(now()->addMinutes(11));
        $this->get('/machine-access')->assertRedirect('/login');
    }

    public function test_saved_pm_draft_survives_revocation(): void
    {
        $draft = $this->createSavedPmDraft($this->operator);
        $session = $this->loginAs($this->operator);
        $this->loginAsAdmin();

        $this->patch("/settings/users/{$this->operator->id}/nonaktifkan")
            ->assertRedirect('/settings/users');

        $this->restoreSession($session, $this->operator);
        $this->get('/machine-access')->assertRedirect('/login');

        $fresh = $draft->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('in_progress', $fresh->status);
        $this->assertNull($fresh->submitted_at);
        $this->assertNull($fresh->deleted_at);
    }

    /**
     * Login nyata Admin dan tangkap session-nya untuk request manajemen.
     */
    private function loginAsAdmin(): void
    {
        $this->flushAuth();
        $this->post('/login', [
            'username' => $this->admin->username,
            'password' => 'admin-password-kuat',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->admin);
    }

    /**
     * Login nyata dan tangkap data session untuk dipakai ulang.
     *
     * @return array<string, mixed>
     */
    private function loginAs(User $user): array
    {
        $this->flushAuth();

        $password = match ($user->username) {
            'admin.revocation' => 'admin-password-kuat',
            'admin.diturunkan' => 'target-admin-password',
            default => 'operator-password-kuat',
        };

        $this->post('/login', [
            'username' => $user->username,
            'password' => $password,
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);

        return session()->all();
    }

    /**
     * Pulihkan session independen yang sebelumnya ditangkap.
     *
     * Reload user dari database agar guard memegang instance dengan versi
     * terbaru; snapshot session sengaja tetap memakai versi login lama.
     *
     * @param  array<string, mixed>  $sessionData
     */
    private function restoreSession(array $sessionData, User $user): void
    {
        $this->flushAuth();
        $this->be(User::query()->findOrFail($user->id));
        $this->withSession($sessionData);
    }

    private function flushAuth(): void
    {
        auth()->logout();
        $this->flushSession();
    }

    private function makeUser(string $username, string $role, string $password): User
    {
        return User::query()->create([
            'name' => ucwords(str_replace('.', ' ', $username)),
            'username' => $username,
            'password' => Hash::make($password),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function makeTemporaryUser(string $username, mixed $expiresAt): User
    {
        $user = $this->makeUser($username, 'operator', 'SandiSementara123');
        $user->forceFill([
            'must_change_password' => true,
            'temporary_password_expires_at' => $expiresAt,
        ])->save();

        return $user->fresh();
    }

    private function createSavedPmDraft(User $operator): PmExecution
    {
        $location = Location::query()->create([
            'location_code' => 'LOC-REVOCATION',
            'location_name' => 'Lokasi Revocation',
            'is_active' => true,
        ]);

        $machine = Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => 'MCH-REVOCATION',
            'machine_name' => 'Mesin Revocation',
            'qr_token' => 'qr-revocation',
            'is_active' => true,
        ]);

        $checksheet = PmChecksheet::query()->create([
            'checksheet_code' => 'CHK-REVOCATION',
            'checksheet_name' => 'Checksheet Revocation',
            'description' => 'Fixture draft revocation.',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $checksheetMachine = PmChecksheetMachine::query()->create([
            'pm_checksheet_id' => $checksheet->id,
            'machine_id' => $machine->id,
            'assigned_at' => now(),
            'created_by' => $this->admin->id,
        ]);

        $schedule = PmSchedule::query()->create([
            'pm_checksheet_machine_id' => $checksheetMachine->id,
            'frequency_type' => 'daily',
            'start_date' => now()->subMonth()->toDateString(),
            'generate_until' => now()->addMonth()->toDateString(),
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $scheduleDate = PmScheduleDate::query()->create([
            'pm_schedule_id' => $schedule->id,
            'machine_id' => $machine->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'scheduled',
        ]);

        return PmExecution::query()->create([
            'pm_schedule_date_id' => $scheduleDate->id,
            'machine_id' => $machine->id,
            'operator_id' => $operator->id,
            'operator_name_snapshot' => $operator->name,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);
    }
}
