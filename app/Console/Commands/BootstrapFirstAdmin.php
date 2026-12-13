<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Rules\AccountPassword;
use App\Services\Auth\ActivityLogService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * Membuat akun Admin pertama ketika tabel users benar-benar kosong.
 *
 * Command ini hanya untuk bootstrap database baru: keberadaan user apa pun
 * (termasuk yang soft-deleted) menolak pembuatan Admin tambahan. Password
 * diminta melalui hidden prompt, tidak pernah diterima sebagai argument atau
 * option CLI, dan tidak pernah dicetak. Pemeriksaan kosong dan insert
 * dilindungi advisory lock MySQL serta transaction agar dua proses bootstrap
 * bersamaan tidak menghasilkan dua Admin.
 */
#[Signature('prime:admin:bootstrap')]
#[Description('Membuat akun Admin pertama ketika tabel users masih kosong.')]
class BootstrapFirstAdmin extends Command
{
    /**
     * Nama advisory lock MySQL untuk serialisasi bootstrap.
     */
    private const LOCK_NAME = 'prime:admin:bootstrap';

    /**
     * Batas waktu tunggu advisory lock dalam detik.
     */
    private const LOCK_TIMEOUT_SECONDS = 10;

    public function __construct(
        protected ActivityLogService $activityLog,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        // Tolak lebih awal sebelum meminta credential apabila database sudah
        // memiliki user, agar password tidak perlu diketik tanpa hasil.
        if (User::withTrashed()->exists()) {
            $this->error('Bootstrap dibatalkan: tabel users sudah berisi data.');

            return self::FAILURE;
        }

        // Samakan normalisasi username dengan form Manajemen Pengguna existing
        // agar akun hasil bootstrap tidak menciptakan konvensi kedua.
        $username = strtolower(trim((string) $this->ask('Username Admin pertama:')));
        $name = trim((string) $this->ask('Nama Admin pertama:'));
        $password = (string) $this->secret('Password Admin:');
        $passwordConfirmation = (string) $this->secret('Konfirmasi password Admin:');

        $validator = Validator::make(
            [
                'username' => $username,
                'name' => $name,
                'password' => $password,
                'password_confirmation' => $passwordConfirmation,
            ],
            [
                'username' => ['required', 'string', 'max:50', Rule::unique('users', 'username')],
                'name' => ['required', 'string', 'max:100'],
                'password' => [
                    'required',
                    'string',
                    Password::min(8),
                    new AccountPassword($username),
                    'confirmed',
                ],
            ],
            [
                'username.required' => 'Username wajib diisi.',
                'username.unique' => 'Username sudah digunakan.',
                'name.required' => 'Nama wajib diisi.',
                'password.required' => 'Password wajib diisi.',
                'password.confirmed' => 'Konfirmasi password tidak cocok.',
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $connection = DB::connection();
        $usesAdvisoryLock = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);

        // MySQL tidak mengunci baris yang belum ada, sehingga transaction saja
        // tidak mencegah dua proses bootstrap membuat Admin ganda. Advisory
        // lock mengunci pada level koneksi sebelum insert.
        if ($usesAdvisoryLock && ! $this->acquireAdvisoryLock()) {
            $this->error('Bootstrap dibatalkan: proses bootstrap lain sedang berjalan.');

            return self::FAILURE;
        }

        try {
            $admin = DB::transaction(function () use ($username, $name, $password): ?User {
                // Periksa ulang di dalam critical section agar keputusan
                // kosong tetap valid setelah lock diperoleh.
                if (User::withTrashed()->exists()) {
                    return null;
                }

                $user = User::query()->create([
                    'name' => $name,
                    'username' => $username,
                    'password' => $password,
                    'role' => 'admin',
                    'is_active' => true,
                ]);

                $this->activityLog->log(
                    request: $this->consoleRequest(),
                    moduleName: 'pengaturan_user',
                    action: 'bootstrap',
                    description: sprintf('Bootstrap Admin pertama %s melalui Artisan.', $user->username),
                    tableName: 'users',
                    recordId: $user->id,
                    // `must_change_password` tidak ada pada allowlist sanitizer
                    // Activity Log, sehingga tidak dikirim agar metadata tidak
                    // tampak tercatat padahal dibuang.
                    newValues: $user->only(['username', 'role', 'is_active']),
                );

                return $user;
            });
        } catch (Throwable $exception) {
            // Jangan gunakan report() apa adanya: QueryException menyertakan
            // binding SQL (password hash) di message sehingga credential dapat
            // masuk application log. Laporkan hanya class dan kode error.
            Log::error('Bootstrap Admin pertama gagal.', [
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);
            $this->error('Bootstrap gagal: akun Admin tidak dibuat.');

            return self::FAILURE;
        } finally {
            // Kegagalan melepas lock tidak boleh menutupi hasil transaksi,
            // tetapi tetap dicatat tanpa detail credential.
            if ($usesAdvisoryLock) {
                try {
                    $this->releaseAdvisoryLock();
                } catch (Throwable $lockException) {
                    Log::warning('Gagal melepas advisory lock bootstrap.', [
                        'exception' => $lockException::class,
                    ]);
                }
            }
        }

        if ($admin === null) {
            $this->error('Bootstrap dibatalkan: tabel users sudah berisi data.');

            return self::FAILURE;
        }

        // Hanya identitas akun yang dicetak; password tidak pernah ditampilkan.
        $this->info(sprintf('Admin pertama dibuat: %s (ID %d).', $admin->username, $admin->id));

        return self::SUCCESS;
    }

    /**
     * Meminta advisory lock MySQL pada koneksi default.
     */
    private function acquireAdvisoryLock(): bool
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
    private function releaseAdvisoryLock(): void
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
