<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserActivityLog;
use App\Providers\TestingDatabaseServiceProvider;
use App\Services\Auth\ActivityLogService;
use App\Services\Auth\TemporaryPasswordIssuer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Membuat atau memverifikasi akun QA development qa-admin dan qa-operator.
 *
 * Command ini memakai lifecycle temporary password existing: akun baru dibuat
 * nonaktif terhadap pengelolaan AI, aktif untuk login, dan wajib mengganti
 * password sementara sebelum mengakses halaman bisnis. Pengulangan hanya
 * memverifikasi akun QA yang sudah terbukti dibuat oleh provisioning ini
 * melalui audit qa_provision yang cocok dengan user ID, username, role, dan
 * actor system; password tidak pernah direset, dicetak, atau dibandingkan
 * dari nilai plaintext.
 *
 * Akun baru hanya dibuat bila penyerahan credential privat tersedia melalui
 * --credential-file di luar repository. Tanpa mekanisme penyerahan yang sah
 * command gagal tertutup sebelum pembuatan akun, sehingga tidak pernah
 * meninggalkan akun unusable. Collision yang belum terbukti milik QA
 * ditolak tanpa reaktivasi. Guard environment dan nama database mengikuti
 * kontrak QA PRIME Google yang disetujui.
 *
 * Advisory lock MySQL/MariaDB dipertahankan hingga transaksi, credential
 * delivery, kompensasi kegagalan, dan audit outcome selesai; lock dilepas
 * pada finally sehingga provisioning lain tidak melihat keadaan setengah
 * jadi. Kompensasi hanya menghapus ID akun yang dibuat oleh invocation itu.
 */
#[Signature('qa:provision-accounts {--credential-file= : Path file credential privat di luar repository untuk akun yang baru dibuat}')]
#[Description('Membuat atau memverifikasi akun QA development Admin dan Operator.')]
class ProvisionQaAccounts extends Command
{
    private const LOCK_NAME = 'prime:qa:provision-accounts';

    private const LOCK_TIMEOUT_SECONDS = 10;

    /**
     * @var array<int, array{username: string, name: string, role: string}>
     */
    private const ACCOUNTS = [
        ['username' => 'qa-admin', 'name' => 'QA Admin', 'role' => 'admin'],
        ['username' => 'qa-operator', 'name' => 'QA Operator', 'role' => 'operator'],
    ];

    public function __construct(
        protected ActivityLogService $activityLog,
        protected TemporaryPasswordIssuer $temporaryPasswords,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        try {
            $this->assertSafeTarget();
            $credentialFile = $this->resolveCredentialFile();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $usesAdvisoryLock = $this->shouldUseAdvisoryLock();

        // Advisory lock menutup race dua proses provisioning yang dapat
        // membuat akun yang sama atau membaca status collision lama. Lock
        // baru dilepas pada finally setelah deliveri credential dan
        // kompensasi selesai agar proses lain tidak melihat keadaan setengah
        // jadi (akun ada tetapi credential belum terserahkan).
        if ($usesAdvisoryLock && ! $this->acquireAdvisoryLock()) {
            $this->error('Provisioning akun QA dibatalkan: proses lain sedang berjalan.');

            return self::FAILURE;
        }

        try {
            $createdCredentials = [];
            $createdUsers = [];

            try {
                $createdUsers = DB::transaction(function () use (&$createdCredentials): array {
                    $created = [];

                    foreach (self::ACCOUNTS as $account) {
                        $user = $this->provisionAccount($account, $createdCredentials);

                        if ($user !== null) {
                            $created[] = [
                                'id' => (int) $user->id,
                                'username' => (string) $user->username,
                            ];
                        }
                    }

                    return $created;
                });
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            } catch (Throwable $exception) {
                // QueryException dapat membawa binding hash ke dalam pesan SQL;
                // catat hanya class dan kode agar credential tidak masuk log.
                Log::error('Provisioning akun QA gagal.', [
                    'exception' => $exception::class,
                    'code' => $exception->getCode(),
                ]);
                $this->error('Provisioning akun QA gagal: akun tidak dibuat.');

                return self::FAILURE;
            }

            // Credential plaintext hanya ditulis setelah transaksi provisioning
            // commit berhasil. Probe tulis sebelum transaksi membuat kegagalan
            // ini nyaris tidak terjadi; bila tetap gagal, kompensasi menghapus
            // akun berdasarkan ID hasil transaksi tanpa menyentuh akun existing.
            // Kegagalan kompensasi dilaporkan untuk penanganan manual.
            if ($createdCredentials !== [] && ! $this->writeCredentialFile($credentialFile, $createdCredentials)) {
                try {
                    $this->compensateFailedDelivery($createdUsers);
                } catch (Throwable $exception) {
                    Log::error('Kompensasi provisioning akun QA gagal.', [
                        'exception' => $exception::class,
                        'code' => $exception->getCode(),
                    ]);
                    $this->error('Provisioning akun QA gagal: credential tidak tersimpan dan kompensasi gagal; akun baru memerlukan penanganan.');

                    return self::FAILURE;
                }

                $this->error('Provisioning akun QA gagal: credential privat tidak dapat disimpan; akun baru yang dibuat pada run ini telah dihapus.');

                return self::FAILURE;
            }

            if ($createdUsers !== []) {
                try {
                    DB::transaction(function () use ($createdUsers): void {
                        foreach ($createdUsers as $createdUser) {
                            $this->activityLog->log(
                                request: $this->consoleRequest(),
                                moduleName: 'pengaturan_user',
                                action: 'qa_provision_delivered',
                                description: 'Credential sementara akun QA telah diserahkan melalui file privat.',
                                tableName: 'users',
                                recordId: $createdUser['id'],
                            );
                        }
                    });
                } catch (Throwable $exception) {
                    Log::error('Pencatatan penyerahan credential QA gagal.', [
                        'exception' => $exception::class,
                        'code' => $exception->getCode(),
                    ]);
                    $this->error('Credential telah ditulis, tetapi bukti penyerahan gagal dicatat; penanganan manual diperlukan.');

                    return self::FAILURE;
                }
            }

            $createdUsernames = array_column($createdUsers, 'username');

            foreach (self::ACCOUNTS as $account) {
                $status = in_array($account['username'], $createdUsernames, true) ? 'dibuat' : 'sudah tersedia';
                $this->info(sprintf('Akun QA %s (%s) %s.', $account['username'], $account['role'], $status));
            }

            // Plaintext temporary password sengaja tidak dikembalikan ke output.
            // Untuk akun yang baru dibuat, credential hanya tersedia pada file
            // privat yang diberikan pemanggil; untuk akun existing, password
            // tidak pernah direset oleh command ini.
            $this->warn('Password sementara tidak ditampilkan pada output command.');

            return self::SUCCESS;
        } finally {
            if ($usesAdvisoryLock) {
                try {
                    $this->releaseAdvisoryLock();
                } catch (Throwable $lockException) {
                    Log::warning('Gagal melepas advisory lock provisioning akun QA.', [
                        'exception' => $lockException::class,
                    ]);
                }
            }
        }
    }

    /**
     * Advisory lock hanya tersedia pada driver MySQL/MariaDB.
     *
     * Method ini dipisah agar pengujian terisolasi dapat memverifikasi urutan
     * acquire/release tanpa membutuhkan server MySQL; perilaku GET_LOCK
     * sebenarnya tetap hanya berlaku pada jalur MySQL/MariaDB.
     */
    protected function shouldUseAdvisoryLock(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Menolak target selain local/testing pada database QA yang disetujui.
     *
     * Database target mengikuti kontrak yang sama dengan TestCase PRIME:
     * SQLite in-memory khusus testing, atau MySQL QA yang disetujui.
     * Database operasional development tidak pernah menjadi target command ini.
     */
    private function assertSafeTarget(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Provisioning akun QA hanya untuk environment local/testing.');
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();

        // SQLite in-memory hanya sah pada environment testing, mengikuti
        // kontrak TestCase yang sudah ada. Driver SQLite lain ditolak.
        if ($driver === 'sqlite') {
            $databaseName = (string) config('database.connections.sqlite.database', '');

            if (app()->environment('testing') && $databaseName === ':memory:') {
                return;
            }

            throw new RuntimeException('Provisioning akun QA memerlukan database testing yang terisolasi.');
        }

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException(
                'Provisioning akun QA memerlukan database MySQL QA yang disetujui: '
                .TestingDatabaseServiceProvider::APPROVED_MYSQL_DATABASE.'.'
            );
        }

        $database = (string) ($connection->selectOne('SELECT DATABASE() AS database_name')->database_name ?? '');

        if ($database !== TestingDatabaseServiceProvider::APPROVED_MYSQL_DATABASE) {
            throw new RuntimeException(
                'Provisioning akun QA memerlukan database MySQL QA yang disetujui: '
                .TestingDatabaseServiceProvider::APPROVED_MYSQL_DATABASE.'.'
            );
        }
    }

    /**
     * Membuat satu akun QA baru atau memverifikasi akun existing yang sah.
     *
     * Akun existing hanya diterima bila seluruh bukti kepemilikan cocok:
     * role, status aktif, tidak trashed, manage_ai=false, dan terdapat audit
     * qa_provision actor system untuk record yang sama dengan new_values
     * username dan role yang sama. Role/status yang cocok tanpa bukti audit
     * ditolak sebagai collision.
     *
     * @param  array{username: string, name: string, role: string}  $account
     * @param  array<string, array{username: string, temporary_password: string}>  $createdCredentials
     * @return User|null Akun yang baru dibuat pada pemanggilan ini, null bila akun existing terverifikasi.
     */
    private function provisionAccount(array $account, array &$createdCredentials): ?User
    {
        $existing = User::withTrashed()
            ->where('username', $account['username'])
            ->first();

        if ($existing !== null) {
            if (! $this->isProvenQaAccount($existing, $account)) {
                throw new RuntimeException(sprintf(
                    'Username %s sudah dipakai akun yang belum terbukti sebagai akun QA yang diharapkan; provisioning dibatalkan.',
                    $account['username'],
                ));
            }

            // Audit pembuatan bukan bukti credential telah terserahkan.
            if (($existing->must_change_password || $existing->temporary_password_expires_at !== null)
                && ! UserActivityLog::query()
                    ->where('actor_type', 'system')
                    ->where('module_name', 'pengaturan_user')
                    ->where('action', 'qa_provision_delivered')
                    ->where('table_name', 'users')
                    ->where('record_id', $existing->id)
                    ->exists()) {
                throw new RuntimeException(sprintf(
                    'Akun QA %s masih memiliki password sementara; verifikasi penyerahan credential atau lakukan reset manual.',
                    $account['username'],
                ));
            }

            return null;
        }

        $user = new User([
            'name' => $account['name'],
            'username' => $account['username'],
            'role' => $account['role'],
            'is_active' => true,
        ]);

        // TemporaryPasswordIssuer menyimpan hash dan lifecycle mandatory
        // change melalui cast password existing; plaintext hanya diteruskan
        // ke buffer pemanggil untuk ditulis ke file privat setelah commit,
        // dan tidak pernah masuk command output maupun Activity Log.
        $temporaryPassword = $this->temporaryPasswords->issue($user);

        $this->activityLog->log(
            request: $this->consoleRequest(),
            moduleName: 'pengaturan_user',
            action: 'qa_provision',
            description: sprintf('Provisioning akun QA %s melalui Artisan.', $user->username),
            tableName: 'users',
            recordId: $user->id,
            newValues: $user->only(['username', 'role', 'is_active']),
        );

        $createdCredentials[$account['username']] = [
            'username' => $account['username'],
            'temporary_password' => $temporaryPassword,
        ];

        return $user;
    }

    /**
     * Kompensasi kegagalan credential delivery setelah transaksi commit.
     *
     * Hanya ID akun yang dikembalikan transaksi provisioning ini yang dihapus.
     * Pencarian ulang berdasarkan username tidak dipakai karena dapat mengenai
     * akun existing lain. Bukti audit qa_provision milik akun tersebut dihapus
     * lebih dahulu agar tidak menyisakan klaim provisioning untuk akun yang
     * sudah tidak ada; kegagalan command tetap terlihat dari exit code dan
     * pesan error tanpa nilai credential.
     *
     * @param  array<int, array{id: int, username: string}>  $createdUsers
     */
    private function compensateFailedDelivery(array $createdUsers): void
    {
        // Audit dan akun harus dibatalkan bersama bila salah satu penghapusan gagal.
        DB::transaction(function () use ($createdUsers): void {
            foreach ($createdUsers as $createdUser) {
                UserActivityLog::query()
                    ->where('actor_type', 'system')
                    ->where('module_name', 'pengaturan_user')
                    ->where('action', 'qa_provision')
                    ->where('table_name', 'users')
                    ->where('record_id', $createdUser['id'])
                    ->delete();

                User::withTrashed()
                    ->whereKey($createdUser['id'])
                    ->where('username', $createdUser['username'])
                    ->forceDelete();
            }
        });
    }

    /**
     * Buktikan kepemilikan QA melalui status akun dan audit provisioning.
     *
     * Audit yang diterima harus berasal dari actor system, module
     * pengaturan_user, action qa_provision, table users, record_id yang
     * sama dengan user ID, dan new_values username/role yang sama. Bukti ini
     * mengikat akun existing ke pembuatan oleh command ini, bukan sekadar
     * kemiripan role dan status.
     *
     * @param  array{username: string, name: string, role: string}  $account
     */
    private function isProvenQaAccount(User $existing, array $account): bool
    {
        if ($existing->role !== $account['role']
            || ! $existing->is_active
            || $existing->trashed()
            || $existing->manage_ai
            || $existing->username !== $account['username']) {
            return false;
        }

        $proof = UserActivityLog::query()
            ->where('actor_type', 'system')
            ->where('module_name', 'pengaturan_user')
            ->where('action', 'qa_provision')
            ->where('table_name', 'users')
            ->where('record_id', $existing->id)
            ->orderByDesc('id')
            ->first();

        if ($proof === null) {
            return false;
        }

        $newValues = $proof->new_values;
        $newValues = is_string($newValues) ? json_decode($newValues, true) : $newValues;

        return is_array($newValues)
            && ($newValues['username'] ?? null) === $account['username']
            && ($newValues['role'] ?? null) === $account['role'];
    }

    /**
     * Validasi mekanisme penyerahan credential privat sebelum transaksi.
     *
     * Option wajib tersedia sebagai mekanisme. Path harus absolut dan
     * berada di luar direktori repository kerja; direktori induk dibuat
     * bila belum ada agar kegagalan delivery terdeteksi sebelum akun
     * dibuat, bukan setelahnya.
     */
    private function resolveCredentialFile(): string
    {
        $path = trim((string) $this->option('credential-file'));

        if ($path === '') {
            throw new RuntimeException(
                'Provisioning akun QA memerlukan --credential-file di luar repository sebagai mekanisme penyerahan credential privat.'
            );
        }

        $isAbsolutePath = str_starts_with($path, DIRECTORY_SEPARATOR)
            || str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;

        if (! $isAbsolutePath) {
            // Path relatif Windows dan POSIX didukung dengan memvalidasi
            // resolusi absolutnya sebelum digunakan.
            $path = getcwd().DIRECTORY_SEPARATOR.$path;
        }

        if (DIRECTORY_SEPARATOR === '\\' && (str_starts_with($path, '\\\\') || str_starts_with($path, '//'))) {
            throw new RuntimeException('Path credential privat tidak valid.');
        }

        $normalized = $this->normalizePath($path);

        $pathSegments = array_map('strtolower', explode(DIRECTORY_SEPARATOR, $normalized));

        if (in_array('..', $pathSegments, true)
            || array_intersect($pathSegments, ['onedrive', 'dropbox', 'google drive', 'googledrive'])
            || is_link($normalized)) {
            throw new RuntimeException('Path credential privat tidak valid.');
        }

        $directory = dirname($normalized);
        $approvedDirectory = null;

        if ($this->requiresApprovedCredentialDirectory()) {
            $home = getenv('USERPROFILE') ?: getenv('HOME');
            $canonicalHome = $home ? realpath($home) : false;
            $approvedDirectory = $canonicalHome === false ? false : $this->normalizePath($canonicalHome.DIRECTORY_SEPARATOR.'prime-google-qa');
            $candidateDirectory = $this->normalizePath($directory);

            if (DIRECTORY_SEPARATOR === '\\') {
                $approvedDirectory = $approvedDirectory === false ? false : strtolower($approvedDirectory);
                $candidateDirectory = strtolower($candidateDirectory);
            }

            if ($approvedDirectory === false || $candidateDirectory !== $approvedDirectory) {
                throw new RuntimeException('Credential QA hanya dapat disimpan langsung di direktori privat prime-google-qa.');
            }
        }

        $existingDirectory = $directory;

        while (! is_dir($existingDirectory)) {
            $parent = dirname($existingDirectory);

            if ($parent === $existingDirectory) {
                throw new RuntimeException('Direktori credential privat tidak valid.');
            }

            $existingDirectory = $parent;
        }

        // Periksa parent kanonis sebelum membuat direktori agar traversal link
        // tidak membuat file atau direktori di dalam repository.
        $this->assertOutsideRepository($existingDirectory);

        if (! File::isDirectory($directory)) {
            File::ensureDirectoryExists($directory);
        }

        $this->assertOutsideRepository($directory);

        if ($approvedDirectory !== null) {
            $canonicalDirectory = realpath($directory);
            $canonicalDirectory = $canonicalDirectory === false ? false : $this->normalizePath($canonicalDirectory);

            if (DIRECTORY_SEPARATOR === '\\' && $canonicalDirectory !== false) {
                $canonicalDirectory = strtolower($canonicalDirectory);
            }

            if ($canonicalDirectory !== $approvedDirectory) {
                throw new RuntimeException('Direktori credential privat tidak valid.');
            }
        }

        // Probe tulis nyata membuktikan direktori dapat ditulis sebelum
        // akun apa pun dibuat; isWritable saja dapat berbohong pada ACL
        // Windows dan cache stat. File probe selalu dihapus sebelum
        // validasi selesai, termasuk saat gagal.
        $probePath = $directory.DIRECTORY_SEPARATOR.'.qa-provision-probe-'.bin2hex(random_bytes(8)).'.tmp';

        try {
            if (File::put($probePath, 'probe') === false || ! File::exists($probePath)) {
                throw new RuntimeException(
                    'Provisioning akun QA memerlukan direktori credential privat yang dapat ditulis.'
                );
            }
        } catch (Throwable) {
            throw new RuntimeException(
                'Provisioning akun QA memerlukan direktori credential privat yang dapat ditulis.'
            );
        } finally {
            File::delete($probePath);
        }

        return $normalized;
    }

    protected function requiresApprovedCredentialDirectory(): bool
    {
        return ! app()->environment('testing');
    }

    /**
     * Bandingkan direktori kanonis dengan root repository, termasuk case Windows.
     */
    private function assertOutsideRepository(string $directory): void
    {
        $canonicalDirectory = realpath($directory);
        $canonicalRepository = realpath(base_path());

        if ($canonicalDirectory === false || $canonicalRepository === false) {
            throw new RuntimeException('Direktori credential privat tidak valid.');
        }

        $directoryPath = $this->normalizePath($canonicalDirectory);
        $repositoryPath = $this->normalizePath($canonicalRepository);
        $directorySegments = array_map('strtolower', explode(DIRECTORY_SEPARATOR, $directoryPath));

        if (array_intersect($directorySegments, ['onedrive', 'dropbox', 'google drive', 'googledrive'])) {
            throw new RuntimeException('Direktori credential privat tidak boleh tersinkronisasi.');
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $directoryPath = strtolower($directoryPath);
            $repositoryPath = strtolower($repositoryPath);
        }

        if ($directoryPath === $repositoryPath
            || str_starts_with($directoryPath, rtrim($repositoryPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Provisioning akun QA memerlukan --credential-file di luar repository.');
        }
    }

    /**
     * Normalisasi path Windows/POSIX untuk perbandingan repository.
     */
    private function normalizePath(string $path): string
    {
        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);

        return rtrim($normalized, DIRECTORY_SEPARATOR) ?: DIRECTORY_SEPARATOR;
    }

    /**
     * Tulis credential akun yang baru dibuat ke file privat pemanggil.
     *
     * File ditulis atomik melalui file sementara pada direktori yang sama
     * lalu dipindahkan menimpa target. Isi hanya memuat username dan
     * temporary password akun yang dibuat pada run ini; tidak ada hash,
     * cookie, atau credential akun existing.
     *
     * @param  array<string, array{username: string, temporary_password: string}>  $createdCredentials
     */
    private function writeCredentialFile(string $path, array $createdCredentials): bool
    {
        $directory = dirname($path);
        $temporaryPath = $directory.DIRECTORY_SEPARATOR.'.qa-provision-'.bin2hex(random_bytes(8)).'.tmp';

        try {
            $payload = json_encode([
                'purpose' => 'prime-google qa provisioning temporary credentials',
                'accounts' => array_values($createdCredentials),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            if ($payload === false) {
                return false;
            }

            $stream = fopen($temporaryPath, 'x');

            if ($stream === false) {
                return false;
            }

            try {
                if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($temporaryPath, 0600)) {
                    return false;
                }

                if (fwrite($stream, $payload) !== strlen($payload)) {
                    return false;
                }
            } finally {
                fclose($stream);
            }

            return File::move($temporaryPath, $path);
        } catch (Throwable) {
            return false;
        } finally {
            // Penulisan parsial (put atau move gagal) tidak boleh
            // meninggalkan file sementara berisi plaintext; file target
            // existing tidak disentuh karena move hanya mengganti setelah
            // seluruh payload berhasil ditulis.
            if (File::exists($temporaryPath)) {
                File::delete($temporaryPath);
            }
        }
    }

    /**
     * Meminta advisory lock MySQL pada koneksi default.
     */
    protected function acquireAdvisoryLock(): bool
    {
        $result = DB::connection()->selectOne(
            'SELECT GET_LOCK(?, ?) AS acquired',
            [self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS],
        );

        return (int) ($result->acquired ?? 0) === 1;
    }

    /**
     * Melepas advisory lock pada koneksi yang sama dengan transaksi.
     */
    protected function releaseAdvisoryLock(): void
    {
        DB::connection()->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::LOCK_NAME]);
    }

    /**
     * Request sintetis agar Activity Log mencatat actor system, bukan Admin lain.
     */
    private function consoleRequest(): Request
    {
        $request = Request::create('/', 'POST');
        $request->setLaravelSession(app('session.store'));

        return $request;
    }
}
