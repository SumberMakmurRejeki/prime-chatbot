<?php

namespace Tests\Feature\Auth;

use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regression B2 untuk mandatory password change, expiry, perlindungan
 * Admin terakhir, dan pencegahan kebocoran credential.
 *
 * Akun temporary hanya memiliki akses ganti password dan logout. Session
 * yang dibuat sebelum expiry juga kehilangan akses setelah expiry dicapai,
 * termasuk untuk formulir ganti password.
 */
class AccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const TEMPORARY_PASSWORD = 'SandiSementara123';

    private const PERMANENT_PASSWORD = 'PasswordBaruKuat123';

    protected User $admin;

    protected User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin.lifecycle', 'admin', 'admin-password-kuat');
        $this->operator = $this->makeTemporaryUser('operator.lifecycle');
    }

    public function test_temporary_login_redirects_to_change_password_and_business_routes_stay_blocked(): void
    {
        $this->post('/login', [
            'username' => $this->operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->assertAuthenticatedAs($this->operator);
        $this->get('/account/change-password')->assertOk()->assertInertia(
            fn ($page) => $page->component('Auth/ChangePassword')
        );
        $this->get('/machine-access')->assertForbidden();
        $this->getJson('/calendar/events')->assertForbidden();
    }

    public function test_valid_temporary_password_can_be_changed_successfully(): void
    {
        $this->travelTo(now()->startOfSecond());
        $operator = $this->makeTemporaryUser('operator.ganti', now()->addHours(24));

        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        // Baseline diambil setelah login: login sendiri me-regenerasi
        // session ID dan menulis timestamp awal session Operator, sehingga
        // nilai-nilai ini menjadi pembanding perubahan akibat ganti
        // password. Nilai session ID tidak pernah dicetak pada assertion.
        $sessionIdBefore = session()->getId();
        $versionBefore = (int) $operator->fresh()->auth_session_version;
        $operatorStartedAtBefore = session('operator_session_started_at');
        $this->assertIsString($operatorStartedAtBefore);

        $this->travel(1)->minutes();
        $this->withCookie(config('session.cookie'), $sessionIdBefore);
        $this->app['auth']->forgetGuards();

        $this->post('/account/change-password', [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => self::PERMANENT_PASSWORD,
            'password_confirmation' => self::PERMANENT_PASSWORD,
        ])->assertRedirect('/machine-access');

        // Ganti password me-regenerasi session dan me-revoke seluruh
        // session lama dengan menaikkan versi tepat satu; snapshot pada
        // session baru harus bertipe integer dan sama dengan versi database
        // agar middleware menerima session ini sebagai penerus yang sah.
        $this->assertTrue($sessionIdBefore !== session()->getId());
        $versionAfter = (int) $operator->fresh()->auth_session_version;
        $this->assertSame($versionBefore + 1, $versionAfter);
        $this->assertIsInt(session('auth_session_version'));
        $this->assertSame($versionAfter, session('auth_session_version'));

        // Teruskan cookie session baru dan lepaskan guard yang di-cache
        // agar request berikutnya memuat identitas dari session seperti
        // request HTTP baru, tanpa mengganti data autentikasi secara manual.
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->app['auth']->forgetGuards();
        $this->get('/machine-access')->assertOk();

        // Timestamp awal session Operator tidak ditulis ulang oleh ganti
        // password, sehingga batas absolut 480 menit tidak diperpanjang.
        $this->assertSame($operatorStartedAtBefore, session('operator_session_started_at'));

        $fresh = $operator->fresh();
        $this->assertFalse($fresh->must_change_password);
        $this->assertNull($fresh->temporary_password_expires_at);
        $this->assertTrue(Hash::check(self::PERMANENT_PASSWORD, (string) $fresh->password));
        $this->assertFalse(Hash::check(self::TEMPORARY_PASSWORD, (string) $fresh->password));
        $this->assertDatabaseHas('user_activity_logs', [
            'module_name' => 'auth',
            'action' => 'password_changed',
            'record_id' => $operator->id,
        ]);

        // Password sementara lama tidak lagi dapat dipakai untuk login.
        $this->post('/logout')->assertRedirect('/login');
        $this->from('/login')->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertSessionHasErrors(['username' => 'Username atau password tidak valid.']);
        $this->assertGuest();
    }

    public function test_temporary_password_change_rejects_wrong_current_same_new_and_policy_violations(): void
    {
        $this->be($this->operator);
        $this->withSession(['auth_session_version' => (int) $this->operator->auth_session_version]);

        $this->post('/account/change-password', [
            'current_password' => 'salah-total-123',
            'password' => self::PERMANENT_PASSWORD,
            'password_confirmation' => self::PERMANENT_PASSWORD,
        ])->assertSessionHasErrors('current_password');

        $this->post('/account/change-password', [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => self::TEMPORARY_PASSWORD,
            'password_confirmation' => self::TEMPORARY_PASSWORD,
        ])->assertSessionHasErrors('password');

        $this->post('/account/change-password', [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => 'pendek7',
            'password_confirmation' => 'pendek7',
        ])->assertSessionHasErrors('password');

        $this->post('/account/change-password', [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('password');

        $this->assertTrue($this->operator->fresh()->must_change_password);
    }

    public function test_expiry_is_enforced_at_request_and_change_password_boundaries(): void
    {
        $this->travelTo(now()->startOfSecond());
        $operator = $this->makeTemporaryUser('operator.expiry', now()->addSeconds(30));

        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        // Satu detik sebelum expiry session temporary masih sah.
        $this->travelTo(now()->addSeconds(29));
        $this->get('/account/change-password')->assertOk();

        // Tepat pada expiry, session yang dibuat sebelum expiry kehilangan
        // akses termasuk halaman ganti password.
        $this->travelTo(now()->addSeconds(1));
        $this->get('/account/change-password')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_temporary_change_at_exact_expiry_is_rejected(): void
    {
        $this->travelTo(now()->startOfSecond());
        $operator = $this->makeTemporaryUser('operator.expiry.post', now()->addSeconds(30));

        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->travelTo(now()->addSeconds(30));

        $this->from('/account/change-password')
            ->post('/account/change-password', [
                'current_password' => self::TEMPORARY_PASSWORD,
                'password' => self::PERMANENT_PASSWORD,
                'password_confirmation' => self::PERMANENT_PASSWORD,
            ])
            ->assertRedirect('/login');
        $this->assertGuest();
        $this->assertTrue($operator->fresh()->must_change_password);
    }

    public function test_temporary_account_with_null_expiry_loses_session(): void
    {
        $operator = $this->makeTemporaryUser('operator.null-expiry', false);

        $this->be($operator);
        $this->withSession(['auth_session_version' => (int) $operator->auth_session_version]);

        $this->post('/account/change-password', [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => self::PERMANENT_PASSWORD,
            'password_confirmation' => self::PERMANENT_PASSWORD,
        ])->assertRedirect('/login');
        $this->assertGuest();
        $this->assertTrue(Hash::check(self::TEMPORARY_PASSWORD, (string) $operator->fresh()->password));
    }

    public function test_guest_cannot_open_change_password_page(): void
    {
        $this->get('/account/change-password')->assertRedirect('/login');
        $this->post('/account/change-password', [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => self::PERMANENT_PASSWORD,
            'password_confirmation' => self::PERMANENT_PASSWORD,
        ])->assertRedirect('/login');
    }

    public function test_last_active_admin_cannot_be_deactivated_deleted_or_demoted(): void
    {
        $this->beAs($this->admin)
            ->patch("/settings/users/{$this->admin->id}/nonaktifkan")
            ->assertSessionHasErrors(['user' => 'Minimal satu Admin harus tetap aktif.']);

        $this->beAs($this->admin)
            ->delete("/settings/users/{$this->admin->id}")
            ->assertSessionHasErrors(['user' => 'Minimal satu Admin harus tetap aktif.']);

        $this->beAs($this->admin)
            ->put("/settings/users/{$this->admin->id}", [
                'name' => $this->admin->name,
                'username' => $this->admin->username,
                'role' => 'operator',
                'is_active' => '1',
            ])
            ->assertSessionHasErrors(['user' => 'Minimal satu Admin harus tetap aktif.']);

        $this->beAs($this->admin)
            ->put("/settings/users/{$this->admin->id}", [
                'name' => $this->admin->name,
                'username' => $this->admin->username,
                'role' => 'admin',
                'is_active' => '0',
            ])
            ->assertSessionHasErrors(['user' => 'Minimal satu Admin harus tetap aktif.']);

        $fresh = $this->admin->fresh();
        $this->assertSame('admin', $fresh->role);
        $this->assertTrue($fresh->is_active);
    }

    public function test_admin_can_be_managed_when_another_active_admin_remains(): void
    {
        $secondAdmin = $this->makeUser('admin.kedua.lifecycle', 'admin');

        $this->beAs($this->admin)
            ->patch("/settings/users/{$secondAdmin->id}/nonaktifkan")
            ->assertRedirect('/settings/users');

        $this->assertFalse($secondAdmin->fresh()->is_active);
    }

    public function test_validation_errors_never_flash_credentials_into_session(): void
    {
        $this->be($this->operator);
        $this->withSession(['auth_session_version' => (int) $this->operator->auth_session_version]);

        $this->post('/account/change-password', [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => 'pendek7',
            'password_confirmation' => 'berbeda123',
        ])->assertSessionHasErrors('password');

        $oldInput = session()->getOldInput();
        $this->assertArrayNotHasKey('current_password', $oldInput);
        $this->assertArrayNotHasKey('password', $oldInput);
        $this->assertArrayNotHasKey('password_confirmation', $oldInput);

        $logJson = (string) UserActivityLog::query()->latest('id')->value('description');
        $this->assertStringNotContainsString(self::PERMANENT_PASSWORD, $logJson);
        $this->assertStringNotContainsString(self::TEMPORARY_PASSWORD, $logJson);
    }

    public function test_reset_by_admin_issues_temporary_credentials_and_requires_admin_password(): void
    {
        $target = $this->makeUser('operator.reset.lifecycle', 'operator', 'password-lama-target');

        $wrong = $this->beAs($this->admin)->patchJson("/settings/users/{$target->id}/reset-password", [
            'admin_password' => 'password-admin-salah',
        ], ['Accept' => 'application/json']);
        $wrong->assertUnprocessable()->assertJsonValidationErrors('admin_password');
        $this->assertTrue(Hash::check('password-lama-target', (string) $target->fresh()->password));

        $this->travelTo(now()->startOfSecond());
        $response = $this->beAs($this->admin)->patchJson("/settings/users/{$target->id}/reset-password", [
            'admin_password' => 'admin-password-kuat',
        ], ['Accept' => 'application/json']);

        $response->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $temporary = $response->json('temporary_password');
        $this->assertIsString($temporary);
        $this->assertSame(12, mb_strlen($temporary));

        $fresh = $target->fresh();
        $this->assertTrue(Hash::check($temporary, (string) $fresh->password));
        $this->assertTrue($fresh->must_change_password);
        $this->assertTrue($fresh->temporary_password_expires_at->equalTo(now()->addHours(24)));
        $this->assertNull($fresh->remember_token);

        // Password sementara hasil reset tidak boleh muncul kembali pada
        // props Inertia halaman daftar pengguna berikutnya.
        $listing = $this->beAs($this->admin)->get('/settings/users')->assertOk();
        $this->assertStringNotContainsString($temporary, (string) $listing->getContent());
    }

    public function test_reset_rate_limits_repeated_wrong_admin_password_attempts(): void
    {
        $target = $this->makeUser('operator.rate.lifecycle', 'operator');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->beAs($this->admin)->patchJson("/settings/users/{$target->id}/reset-password", [
                'admin_password' => 'salah-berulang-'.$attempt,
            ], ['Accept' => 'application/json'])->assertUnprocessable();
        }

        $this->beAs($this->admin)->patchJson("/settings/users/{$target->id}/reset-password", [
            'admin_password' => 'admin-password-kuat',
        ], ['Accept' => 'application/json'])->assertStatus(429);
    }

    public function test_reset_is_rejected_for_operator_and_guest_actors(): void
    {
        $target = $this->makeUser('operator.target.lifecycle', 'operator');
        // Aktor operator permanen biasa menguji gerbang role Admin, bukan
        // blokir password sementara. Akun temporary $this->operator memang
        // ditolak lebih awal oleh middleware mandatory change (403 polos).
        $permanentOperator = $this->makeUser('operator.permanen.lifecycle', 'operator');

        $this->beAs($permanentOperator)
            ->patch("/settings/users/{$target->id}/reset-password", ['admin_password' => 'apa-saja-12345'])
            ->assertForbidden();

        auth()->logout();
        $this->flushSession();
        $this->from('/settings/users')
            ->patch("/settings/users/{$target->id}/reset-password", ['admin_password' => 'apa-saja-12345'])
            ->assertRedirect('/login');
    }

    public function test_failed_reset_never_flashes_admin_password_into_session(): void
    {
        $target = $this->makeUser('operator.flash.lifecycle', 'operator');

        $this->beAs($this->admin)
            ->patch("/settings/users/{$target->id}/reset-password", ['admin_password' => 'password-admin-salah'])
            ->assertSessionHasErrors('admin_password');

        $oldInput = session()->getOldInput();
        $this->assertArrayNotHasKey('admin_password', $oldInput);
    }

    public function test_non_json_reset_request_is_rejected_before_any_reset(): void
    {
        $target = $this->makeUser('operator.nonjson.lifecycle', 'operator', 'password-lama-target');

        $this->beAs($this->admin)
            ->patch("/settings/users/{$target->id}/reset-password", ['admin_password' => 'admin-password-kuat'])
            ->assertStatus(406);

        $fresh = $target->fresh();
        $this->assertTrue(Hash::check('password-lama-target', (string) $fresh->password));
        $this->assertFalse($fresh->must_change_password);
    }

    public function test_temporary_operator_qr_destination_survives_mandatory_password_change(): void
    {
        $machine = $this->makeMachine('MCH-LC-001', 'qr-lc-001');
        $operator = $this->makeTemporaryUser('operator.qr.lifecycle', now()->addHours(24));

        $this->get('/qr/qr-lc-001')->assertRedirect('/login');

        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->assertSame(route('machines.show', $machine->machine_code), session('validated_redirect_to'));

        $this->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect(route('machines.show', $machine->machine_code));

        // Tujuan dikonsumsi tepat sekali; tidak tersisa di session baru.
        $this->assertNull(session('validated_redirect_to'));
    }

    public function test_temporary_admin_qr_destination_survives_mandatory_password_change(): void
    {
        $machine = $this->makeMachine('MCH-LC-002', 'qr-lc-002');
        $admin = $this->makeTemporaryUser('admin.qr.lifecycle', now()->addHours(24), 'admin');

        $this->get('/qr/qr-lc-002')->assertRedirect('/login');

        $this->post('/login', [
            'username' => $admin->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect(route('machines.show', $machine->machine_code));

        $this->assertNull(session('validated_redirect_to'));
    }

    public function test_temporary_admin_without_qr_falls_back_to_dashboard_after_password_change(): void
    {
        $admin = $this->makeTemporaryUser('admin.plain.lifecycle', now()->addHours(24), 'admin');

        $this->post('/login', [
            'username' => $admin->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect('/dashboard');
    }

    public function test_stale_qr_destination_is_discarded_when_next_login_has_no_qr(): void
    {
        $machine = $this->makeMachine('MCH-LC-003', 'qr-lc-003');
        $operator = $this->makeTemporaryUser('operator.stale.lifecycle', now()->addHours(24));

        $this->get('/qr/qr-lc-003')->assertRedirect('/login');
        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');
        $this->assertSame(route('machines.show', $machine->machine_code), session('validated_redirect_to'));

        $this->post('/logout')->assertRedirect('/login');
        $this->app['auth']->forgetGuards();

        // Tanam sisa tujuan QR pada session secara sengaja; jangan flushSession
        // agar test gagal bila LoginResponse berhenti membersihkan key ini.
        $staleDestination = route('machines.show', $machine->machine_code);
        $this->withSession(['validated_redirect_to' => $staleDestination]);
        $this->assertSame($staleDestination, session('validated_redirect_to'));

        // Login baru tanpa QR tidak boleh mewarisi tujuan QR sesi sebelumnya.
        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->assertNull(session('validated_redirect_to'));

        $this->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect('/machine-access');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string}>
     */
    public static function validMachineQrProvider(): array
    {
        return [
            'operator alfanumerik aktif' => ['operator', 'MCH-LC-101', true, 'active'],
            'admin spasi aktif' => ['admin', 'MCH LC 102', true, 'active'],
            'operator spasi aktif' => ['operator', 'MCH LC 103', true, 'active'],
            'admin unicode aktif' => ['admin', 'MCH-ÜNÏ-104', true, 'active'],
            'operator unicode aktif' => ['operator', 'MCH-ÜNÏ-105', true, 'active'],
            'admin nonaktif' => ['admin', 'MCH-NONAKTIF-106', false, 'inactive'],
            'operator nonaktif' => ['operator', 'MCH-NONAKTIF-107', false, 'inactive'],
            'admin pensiun' => ['admin', 'MCH-PENSIUN-108', false, 'retired'],
            'operator pensiun' => ['operator', 'MCH-PENSIUN-109', false, 'retired'],
        ];
    }

    #[DataProvider('validMachineQrProvider')]
    public function test_qr_destination_round_trips_after_password_change_for_valid_machine_codes(
        string $role,
        string $machineCode,
        bool $isActive,
        string $lifecycleStatus,
    ): void {
        $machine = $this->makeMachine(
            $machineCode,
            'qr-fix-'.md5($role.$machineCode),
            $isActive,
            $lifecycleStatus,
        );
        $username = 'user.qr.fix.'.substr(md5($role.$machineCode), 0, 12);
        $user = $this->makeTemporaryUser($username, now()->addHours(24), $role);

        $this->get('/qr/'.$machine->qr_token)->assertRedirect('/login');

        $this->post('/login', [
            'username' => $user->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $destination = route('machines.show', $machine->machine_code);
        $this->assertSame($destination, session('validated_redirect_to'));

        $this->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect($destination);
        $this->assertNull(session('validated_redirect_to'));

        $this->withCookie(config('session.cookie'), session()->getId());
        $this->app['auth']->forgetGuards();
        $this->get($destination)->assertOk();
    }

    public function test_removed_machine_destination_falls_back_to_role_default(): void
    {
        $machine = $this->makeMachine('MCH-LC-004', 'qr-lc-004');
        $operator = $this->makeTemporaryUser('operator.removed.lifecycle', now()->addHours(24));

        $this->get('/qr/qr-lc-004')->assertRedirect('/login');
        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        // Mesin dihapus setelah login sebelum password sementara diganti;
        // tujuan yang tidak lagi tersedia tidak boleh menghasilkan 404.
        $machine->delete();

        $this->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect('/machine-access');
        $this->assertNull(session('validated_redirect_to'));
    }

    public function test_tampered_qr_destination_is_rejected_and_falls_back(): void
    {
        $this->makeMachine('MCH-LC-005', 'qr-lc-005');
        $operator = $this->makeTemporaryUser('operator.tamper.lifecycle', now()->addHours(24));

        $this->get('/qr/qr-lc-005')->assertRedirect('/login');
        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->withSession(['validated_redirect_to' => 'https://evil.example/machines/MCH-LC-005'])
            ->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect('/machine-access');

        $this->assertNull(session('validated_redirect_to'));
    }

    public function test_invalid_qr_token_leaves_no_destination_before_password_change(): void
    {
        $operator = $this->makeTemporaryUser('operator.invalidqr.lifecycle', now()->addHours(24));

        $this->get('/qr/qr-tidak-ada')->assertRedirect(route('machine-not-found'));

        $this->post('/login', [
            'username' => $operator->username,
            'password' => self::TEMPORARY_PASSWORD,
        ])->assertRedirect('/account/change-password');

        $this->assertNull(session('validated_redirect_to'));

        $this->post('/account/change-password', $this->changePasswordPayload())
            ->assertRedirect('/machine-access');
    }

    /**
     * Payload ganti password sementara yang valid.
     *
     * @return array<string, string>
     */
    private function changePasswordPayload(): array
    {
        return [
            'current_password' => self::TEMPORARY_PASSWORD,
            'password' => self::PERMANENT_PASSWORD,
            'password_confirmation' => self::PERMANENT_PASSWORD,
        ];
    }

    private function makeMachine(
        string $machineCode,
        string $qrToken,
        bool $isActive = true,
        string $lifecycleStatus = 'active',
    ): Machine {
        $location = Location::query()->firstOrCreate(
            ['location_code' => 'LOC-LC'],
            ['location_name' => 'Line Lifecycle', 'is_active' => true],
        );

        return Machine::query()->create([
            'location_id' => $location->id,
            'machine_code' => $machineCode,
            'machine_name' => 'Mesin Lifecycle',
            'qr_token' => $qrToken,
            'is_active' => $isActive,
            'lifecycle_status' => $lifecycleStatus,
        ]);
    }

    /**
     * Autentikasi test dengan snapshot session versi akun saat ini.
     * Tanpa snapshot ini middleware B2 menolak session actingAs polos.
     */
    private function beAs(User $user): static
    {
        return $this->actingAs($user)
            ->withSession(['auth_session_version' => (int) $user->fresh()->auth_session_version]);
    }

    private function makeUser(string $username, string $role, string $password = 'password'): User
    {
        return User::query()->create([
            'name' => ucwords(str_replace('.', ' ', $username)),
            'username' => $username,
            'password' => Hash::make($password),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    /**
     * Buat akun temporary. False berarti expiry null secara eksplisit.
     */
    private function makeTemporaryUser(string $username, mixed $expiresAt = null, string $role = 'operator'): User
    {
        $user = $this->makeUser($username, $role, self::TEMPORARY_PASSWORD);
        $user->forceFill([
            'must_change_password' => true,
            'temporary_password_expires_at' => $expiresAt === false ? null : ($expiresAt ?? now()->addHours(24)),
        ])->save();

        return $user->fresh();
    }
}
