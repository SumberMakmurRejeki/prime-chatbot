<?php

namespace Tests\Feature\Auth;

use App\Console\Commands\ProvisionQaAccounts;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\Auth\ActivityLogService;
use App\Services\Auth\TemporaryPasswordIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Regression provisioning akun QA development.
 *
 * Command wajib membuat akun qa-admin dan qa-operator melalui lifecycle
 * temporary password existing hanya bila penyerahan credential privat
 * tersedia, tidak pernah mencetak credential, dan pada pengulangan hanya
 * menerima akun existing yang terbukti oleh audit qa_provision tanpa
 * mengubah password-nya.
 */
class QaAccountProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private string $credentialFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->credentialFile = sys_get_temp_dir().DIRECTORY_SEPARATOR
            .'prime-qa-provision-test-'.bin2hex(random_bytes(8)).DIRECTORY_SEPARATOR.'credentials.json';
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->credentialFile));

        parent::tearDown();
    }

    /**
     * Parameter credential privat untuk satu pemanggilan command test.
     *
     * @return array<string, string>
     */
    private function credentialFileOption(): array
    {
        return ['--credential-file' => $this->credentialFile];
    }

    public function test_provisioning_creates_qa_accounts_with_temporary_password_lifecycle(): void
    {
        $this->artisan('qa:provision-accounts', $this->credentialFileOption())
            ->expectsOutputToContain('qa-admin')
            ->assertExitCode(0);

        $admin = User::query()->where('username', 'qa-admin')->firstOrFail();
        $operator = User::query()->where('username', 'qa-operator')->firstOrFail();

        $this->assertSame('admin', $admin->role);
        $this->assertSame('operator', $operator->role);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($operator->is_active);
        $this->assertTrue($admin->must_change_password);
        $this->assertTrue($operator->must_change_password);
        $this->assertNotNull($admin->temporary_password_expires_at);
        $this->assertNotNull($operator->temporary_password_expires_at);
        $this->assertFalse($admin->manage_ai);

        // Activity Log hanya membuktikan kejadian provisioning; credential
        // temporary tidak boleh tersimpan dalam payload audit.
        $log = UserActivityLog::query()
            ->where('module_name', 'pengaturan_user')
            ->where('action', 'qa_provision')
            ->firstOrFail();
        $this->assertSame('system', $log->actor_type);
        $this->assertStringNotContainsString('temporary_password', (string) json_encode($log->getAttributes()));

        // Credential hanya tersedia pada file privat di luar repository dan
        // setiap plaintext harus cocok dengan hash yang tersimpan.
        $this->assertFileExists($this->credentialFile);
        $payload = json_decode(File::get($this->credentialFile), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertCount(2, $payload['accounts'] ?? []);

        foreach (['qa-admin' => $admin, 'qa-operator' => $operator] as $username => $user) {
            $account = collect($payload['accounts'])->firstWhere('username', $username);
            $this->assertIsArray($account);
            $this->assertTrue(Hash::check($account['temporary_password'], (string) $user->password));
            $this->assertStringNotContainsString($user->password, File::get($this->credentialFile));
        }
    }

    public function test_provisioning_is_idempotent_and_never_resets_existing_qa_password(): void
    {
        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(0);
        $admin = User::query()->where('username', 'qa-admin')->firstOrFail();
        $operator = User::query()->where('username', 'qa-operator')->firstOrFail();
        $existingCredentialPayload = File::get($this->credentialFile);

        // Credential yang sudah diserahkan tetap idempotent sebelum login pertama.
        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(0);
        $this->assertSame($existingCredentialPayload, File::get($this->credentialFile));

        // Tandai akun sebagai akun QA yang sudah menyelesaikan lifecycle.
        $admin->forceFill([
            'must_change_password' => false,
            'temporary_password_expires_at' => null,
        ])->save();
        $operator->forceFill([
            'must_change_password' => false,
            'temporary_password_expires_at' => null,
        ])->save();
        $adminHash = $admin->fresh()->password;
        $operatorHash = $operator->fresh()->password;

        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(0);

        // Run idempotent tidak membuat akun baru sehingga file credential
        // existing tidak boleh ditulis ulang atau dihapus.
        $this->assertSame($existingCredentialPayload, File::get($this->credentialFile));

        $this->assertSame(2, User::withTrashed()->count());
        $this->assertSame($adminHash, $admin->fresh()->password);
        $this->assertSame($operatorHash, $operator->fresh()->password);
        $this->assertFalse($admin->fresh()->must_change_password);
        $this->assertFalse($operator->fresh()->must_change_password);
        $this->assertSame(
            2,
            UserActivityLog::query()
                ->where('module_name', 'pengaturan_user')
                ->where('action', 'qa_provision')
                ->count()
        );
    }

    public function test_provisioning_rejects_username_collision_that_is_not_proven_qa_account(): void
    {
        $collision = User::factory()->create([
            'username' => 'qa-admin',
            'role' => 'operator',
            'is_active' => true,
        ]);
        $collisionHash = $collision->password;

        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(1);

        $this->assertSame('operator', $collision->fresh()->role);
        $this->assertSame($collisionHash, $collision->fresh()->password);
        $this->assertDatabaseMissing('users', ['username' => 'qa-operator']);
        $this->assertSame(
            0,
            UserActivityLog::query()
                ->where('module_name', 'pengaturan_user')
                ->where('action', 'qa_provision')
                ->count()
        );
    }

    public function test_provisioning_rejects_matching_collision_without_qa_ownership_proof(): void
    {
        // Role/status cocok tetapi tanpa audit qa_provision bukan bukti
        // kepemilikan QA; akun tidak boleh diterima sebagai akun terprovisi.
        $collision = User::factory()->create([
            'username' => 'qa-admin',
            'role' => 'admin',
            'is_active' => true,
            'manage_ai' => false,
        ]);
        $collisionHash = $collision->password;

        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(1);

        $this->assertSame($collisionHash, $collision->fresh()->password);
        $this->assertDatabaseMissing('users', ['username' => 'qa-operator']);
        $this->assertFileDoesNotExist($this->credentialFile);
    }

    public function test_provisioning_rejects_inactive_or_soft_deleted_qa_collision_without_reactivation(): void
    {
        $inactive = User::factory()->create([
            'username' => 'qa-admin',
            'role' => 'admin',
            'is_active' => false,
        ]);
        $deleted = User::factory()->create([
            'username' => 'qa-operator',
            'role' => 'operator',
            'is_active' => true,
        ]);
        $deleted->delete();

        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(1);

        $this->assertFalse($inactive->fresh()->is_active);
        $this->assertTrue($deleted->fresh()->trashed());
        $this->assertSame(2, User::withTrashed()->count());
    }

    public function test_provisioning_fails_closed_without_private_credential_delivery(): void
    {
        // Tanpa mekanisme penyerahan credential privat, command menolak
        // sebelum pembuatan akun agar tidak meninggalkan akun unusable.
        $this->artisan('qa:provision-accounts')->assertExitCode(1);

        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_provisioning_rejects_credential_file_inside_repository(): void
    {
        $repositoryFile = base_path('qa-provision-credentials-test.json');

        try {
            $this->artisan('qa:provision-accounts', [
                '--credential-file' => $repositoryFile,
            ])->assertExitCode(1);

            $this->assertSame(0, User::withTrashed()->count());
            $this->assertFileDoesNotExist($repositoryFile);
        } finally {
            File::delete($repositoryFile);
        }
    }

    public function test_provisioning_creates_the_approved_directory_when_it_does_not_exist(): void
    {
        $home = sys_get_temp_dir().DIRECTORY_SEPARATOR.'prime-qa-home-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($home);
        $oldProfile = getenv('USERPROFILE');
        putenv('USERPROFILE='.$home);
        $path = $home.DIRECTORY_SEPARATOR.'prime-google-qa'.DIRECTORY_SEPARATOR.'credentials.json';

        $command = new class(app(ActivityLogService::class), app(TemporaryPasswordIssuer::class)) extends ProvisionQaAccounts
        {
            protected $signature = 'qa:provision-accounts {--credential-file=}';

            protected function requiresApprovedCredentialDirectory(): bool
            {
                return true;
            }
        };
        $command->setLaravel($this->app);

        try {
            $this->assertSame(0, $command->run(new ArrayInput(['--credential-file' => $path]), new NullOutput));
            $this->assertFileExists($path);
        } finally {
            $oldProfile === false ? putenv('USERPROFILE') : putenv('USERPROFILE='.$oldProfile);
            File::deleteDirectory($home);
        }
    }

    public function test_provisioning_rejects_parent_traversal_before_creating_accounts(): void
    {
        $path = dirname(base_path()).DIRECTORY_SEPARATOR.'outside'.DIRECTORY_SEPARATOR.'..'
            .DIRECTORY_SEPARATOR.basename(base_path()).DIRECTORY_SEPARATOR.'credentials.json';

        $this->artisan('qa:provision-accounts', ['--credential-file' => $path])->assertExitCode(1);

        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_provisioning_rejects_synchronized_directory_names(): void
    {
        foreach (['OneDrive', 'Dropbox', 'Google Drive'] as $directory) {
            $path = dirname($this->credentialFile).DIRECTORY_SEPARATOR.$directory
                .DIRECTORY_SEPARATOR.'credentials.json';

            $this->artisan('qa:provision-accounts', ['--credential-file' => $path])->assertExitCode(1);
        }

        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_provisioning_rejects_case_variant_of_windows_repository_path(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Perbandingan case ini khusus Windows.');
        }

        $path = strtoupper(base_path()).DIRECTORY_SEPARATOR.'credentials.json';

        $this->artisan('qa:provision-accounts', ['--credential-file' => $path])->assertExitCode(1);
        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_provisioning_rejects_windows_device_and_unc_paths(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Path device dan UNC hanya berlaku pada Windows.');
        }

        foreach (['\\\\localhost\\c$\\credentials.json', '\\\\.\\C:\\credentials.json'] as $path) {
            $this->artisan('qa:provision-accounts', ['--credential-file' => $path])->assertExitCode(1);
        }

        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_provisioning_rejects_directory_link_into_repository(): void
    {
        File::ensureDirectoryExists(dirname($this->credentialFile));
        $link = dirname($this->credentialFile).DIRECTORY_SEPARATOR.'repository';

        if (! @symlink(base_path(), $link)) {
            $this->markTestSkipped('Pembuatan symbolic link tidak tersedia pada sistem ini.');
        }

        try {
            $this->artisan('qa:provision-accounts', [
                '--credential-file' => $link.DIRECTORY_SEPARATOR.'credentials.json',
            ])->assertExitCode(1);

            $this->assertSame(0, User::withTrashed()->count());
        } finally {
            unlink($link);
        }
    }

    public function test_provisioning_rejects_windows_junction_into_repository(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Junction hanya berlaku pada Windows.');
        }

        File::ensureDirectoryExists(dirname($this->credentialFile));
        $link = dirname($this->credentialFile).DIRECTORY_SEPARATOR.'repository-junction';
        $process = new Process(['cmd', '/c', 'mklink', '/J', $link, base_path()]);
        $process->run();

        if (! $process->isSuccessful()) {
            $this->markTestSkipped('Pembuatan junction tidak tersedia pada sistem ini.');
        }

        try {
            $this->artisan('qa:provision-accounts', [
                '--credential-file' => $link.DIRECTORY_SEPARATOR.'credentials.json',
            ])->assertExitCode(1);

            $this->assertSame(0, User::withTrashed()->count());
        } finally {
            rmdir($link);
        }
    }

    public function test_provisioning_does_not_print_passwords(): void
    {
        $exitCode = Artisan::call('qa:provision-accounts', $this->credentialFileOption());
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);

        // Output command tidak boleh memuat hash password tersimpan maupun
        // plaintext dari file credential privat, dan setiap password akun
        // QA harus tersimpan sebagai hash bcrypt.
        $credentialPayload = json_decode(File::get($this->credentialFile), true, flags: JSON_THROW_ON_ERROR);

        foreach (User::query()->whereIn('username', ['qa-admin', 'qa-operator'])->get() as $user) {
            $storedHash = (string) $user->getRawOriginal('password');
            $account = collect($credentialPayload['accounts'])->firstWhere('username', $user->username);

            $this->assertIsArray($account);
            $this->assertStringNotContainsString($storedHash, $output);
            $this->assertStringNotContainsString($account['temporary_password'], $output);
            $this->assertTrue(Hash::isHashed($storedHash));
        }
    }

    public function test_credential_delivery_failure_removes_only_accounts_created_by_that_run(): void
    {
        // Run awal membuat kedua akun beserta bukti audit dan file credential.
        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(0);

        $admin = User::query()->where('username', 'qa-admin')->firstOrFail();
        $operator = User::query()->where('username', 'qa-operator')->firstOrFail();
        $admin->forceFill([
            'must_change_password' => false,
            'temporary_password_expires_at' => null,
        ])->save();

        // Sisakan qa-admin sebagai akun existing; qa-operator dihapus bersama
        // bukti auditnya agar run berikutnya membuat tepat satu akun baru.
        UserActivityLog::query()
            ->where('action', 'qa_provision')
            ->where('record_id', $operator->id)
            ->delete();
        $operator->forceDelete();

        // Path credential dijadikan direktori agar penulisan file gagal
        // setelah transaksi commit, sehingga jalur kompensasi dieksekusi.
        File::delete($this->credentialFile);
        File::makeDirectory($this->credentialFile);

        $this->artisan('qa:provision-accounts', $this->credentialFileOption())->assertExitCode(1);

        // Akun existing tidak boleh tersentuh, akun baru harus hilang, dan
        // tidak boleh tersisa klaim audit provisioning untuk akun tersebut.
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'username' => 'qa-admin']);
        $this->assertFalse(User::withTrashed()->where('username', 'qa-operator')->exists());
        $this->assertSame(1, User::withTrashed()->count());
        $this->assertSame(1, UserActivityLog::query()->where('action', 'qa_provision')->count());
        $this->assertSame(
            $admin->id,
            (int) UserActivityLog::query()->where('action', 'qa_provision')->value('record_id')
        );

        // Penulisan parsial tidak boleh meninggalkan file sementara berisi
        // plaintext credential di direktori tujuan.
        $this->assertSame([], glob(dirname($this->credentialFile).DIRECTORY_SEPARATOR.'.qa-provision-*.tmp') ?: []);
    }

    public function test_failed_compensation_rolls_back_account_and_audit_deletions(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Skenario trigger kegagalan ini menggunakan SQLite terisolasi.');
        }

        File::ensureDirectoryExists(dirname($this->credentialFile));
        File::makeDirectory($this->credentialFile);

        DB::unprepared("CREATE TRIGGER reject_qa_user_delete BEFORE DELETE ON users WHEN OLD.username = 'qa-operator' BEGIN SELECT RAISE(ABORT, 'delete failed'); END");

        try {
            $this->artisan('qa:provision-accounts', $this->credentialFileOption())
                ->expectsOutputToContain('kompensasi gagal')
                ->assertExitCode(1);

            $this->assertSame(2, User::withTrashed()->whereIn('username', ['qa-admin', 'qa-operator'])->count());
            $this->assertSame(2, UserActivityLog::query()->where('action', 'qa_provision')->count());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS reject_qa_user_delete');
        }

        $this->artisan('qa:provision-accounts', $this->credentialFileOption())
            ->expectsOutputToContain('masih memiliki password sementara')
            ->assertExitCode(1);
    }

    public function test_advisory_lock_held_through_credential_delivery_on_success(): void
    {
        $command = $this->recordingProvisionCommand($this->credentialFile);

        $exitCode = $command->run(
            new ArrayInput(['--credential-file' => $this->credentialFile]),
            new NullOutput,
        );

        $this->assertSame(0, $exitCode);
        $this->assertSame(['acquire', 'release'], $command->events);

        // Saat release dipanggil, kedua akun sudah ada dan file credential
        // sudah selesai ditulis: lock mencakup credential delivery.
        $this->assertSame(['qa-admin', 'qa-operator'], $command->usernamesWhenReleased);
        $this->assertTrue($command->credentialFileExistedWhenReleased);
    }

    public function test_advisory_lock_held_through_compensation_on_delivery_failure(): void
    {
        // Path credential dijadikan direktori agar delivery gagal setelah
        // transaksi commit dan kompensasi harus berjalan sebelum release.
        File::ensureDirectoryExists(dirname($this->credentialFile));
        File::makeDirectory($this->credentialFile);

        $command = $this->recordingProvisionCommand($this->credentialFile);

        $exitCode = $command->run(
            new ArrayInput(['--credential-file' => $this->credentialFile]),
            new NullOutput,
        );

        $this->assertSame(1, $exitCode);
        $this->assertSame(['acquire', 'release'], $command->events);

        // Saat release dipanggil, akun baru sudah dihapus dan bukti audit
        // provisioning tidak tersisa: lock mencakup kompensasi.
        $this->assertSame([], $command->usernamesWhenReleased);
        $this->assertSame(0, User::withTrashed()->count());
        $this->assertSame(0, UserActivityLog::query()->where('action', 'qa_provision')->count());
    }

    /**
     * Command provisioning dengan advisory lock palsu untuk menguji urutan.
     *
     * Hanya urutan acquire/release terhadap delivery dan kompensasi yang
     * diuji di SQLite. Perilaku GET_LOCK/RELEASE_LOCK MySQL tetap tidak
     * dibuktikan oleh test ini.
     */
    private function recordingProvisionCommand(string $credentialFile): ProvisionQaAccounts
    {
        $command = new class(app(ActivityLogService::class), app(TemporaryPasswordIssuer::class)) extends ProvisionQaAccounts
        {
            // Attribute #[Signature] tidak diwarisi oleh kelas anonim, jadi
            // definisi input yang sama dideklarasikan ulang di sini.
            protected $signature = 'qa:provision-accounts {--credential-file= : Path file credential privat di luar repository}';

            /** @var array<int, string> */
            public array $events = [];

            /** @var array<int, string> */
            public array $usernamesWhenReleased = [];

            public bool $credentialFileExistedWhenReleased = false;

            public string $credentialPath = '';

            protected function shouldUseAdvisoryLock(): bool
            {
                return true;
            }

            protected function acquireAdvisoryLock(): bool
            {
                $this->events[] = 'acquire';

                return true;
            }

            protected function releaseAdvisoryLock(): void
            {
                $this->events[] = 'release';
                $this->usernamesWhenReleased = User::withTrashed()
                    ->orderBy('id')
                    ->pluck('username')
                    ->all();
                $this->credentialFileExistedWhenReleased = File::exists($this->credentialPath);
            }
        };

        $command->credentialPath = $credentialFile;
        $command->setLaravel($this->app);

        return $command;
    }
}
