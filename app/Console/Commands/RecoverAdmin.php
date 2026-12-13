<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Rules\AccountPassword;
use App\Services\Auth\AccountSessionRevoker;
use App\Services\Auth\ActivityLogService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * Memulihkan akses Admin aktif yang credential-nya tidak dapat dipakai.
 *
 * Command ini hanya tersedia setelah ditemukan mekanisme revocation yang
 * terbukti: password permanen baru disimpan melalui cast `hashed`, flag dan
 * expiry password sementara dibersihkan, lalu AccountSessionRevoker
 * menaikkan versi session dan mengosongkan remember token di dalam transaksi
 * yang sama. Password baru hanya diterima melalui hidden prompt dan tidak
 * pernah diterima sebagai argument atau option CLI maupun dicetak. Command
 * tidak membuat akun baru dan tidak mengubah role atau status akun.
 */
#[Signature('prime:admin:recover {user : Username atau ID Admin aktif yang dipulihkan.}')]
#[Description('Memulihkan password Admin aktif dan mencabut seluruh session lamanya.')]
class RecoverAdmin extends Command
{
    public function __construct(
        protected ActivityLogService $activityLog,
        protected AccountSessionRevoker $sessionRevoker,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $identifier = trim((string) $this->argument('user'));

        if ($identifier === '') {
            $this->error('Target recovery wajib diisi.');

            return self::FAILURE;
        }

        $target = ctype_digit($identifier)
            ? User::query()->find((int) $identifier)
            : User::query()->where('username', strtolower($identifier))->first();

        if (! $target) {
            $this->error('Target recovery tidak ditemukan.');

            return self::FAILURE;
        }

        if ($target->role !== 'admin') {
            $this->error('Target recovery harus berrole Admin.');

            return self::FAILURE;
        }

        if (! $target->is_active) {
            $this->error('Target recovery harus aktif.');

            return self::FAILURE;
        }

        $this->line(sprintf('Target recovery: %s (@%s, ID %d).', $target->name, $target->username, $target->id));

        if (! $this->confirm('Pulihkan akses Admin ini dan cabut seluruh session lamanya?')) {
            $this->warn('Recovery dibatalkan.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password baru Admin:');
        $passwordConfirmation = (string) $this->secret('Konfirmasi password baru Admin:');

        $validator = Validator::make(
            [
                'password' => $password,
                'password_confirmation' => $passwordConfirmation,
            ],
            [
                'password' => [
                    'required',
                    'string',
                    Password::min(8),
                    new AccountPassword($target->username),
                    'confirmed',
                ],
            ],
            [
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

        try {
            DB::transaction(function () use ($target, $password): void {
                // Kunci record target agar tidak ada login atau tindakan
                // lifecycle bersamaan yang membaca versi usang.
                $locked = User::query()->lockForUpdate()->findOrFail($target->id);

                if ($locked->role !== 'admin' || ! $locked->is_active) {
                    throw new \RuntimeException('Target recovery tidak lagi Admin aktif.');
                }

                $locked->forceFill([
                    'password' => $password,
                    'must_change_password' => false,
                    'temporary_password_expires_at' => null,
                ])->saveOrFail();

                $this->sessionRevoker->revoke($locked);

                $this->activityLog->log(
                    request: $this->consoleRequest(),
                    moduleName: 'pengaturan_user',
                    action: 'recover',
                    description: sprintf('Recovery Admin %s melalui Artisan.', $locked->username),
                    tableName: 'users',
                    recordId: $locked->id,
                    oldValues: ['must_change_password' => $locked->getOriginal('must_change_password')],
                    newValues: ['must_change_password' => false],
                );
            });
        } catch (Throwable $exception) {
            // Jangan gunakan report() apa adanya: QueryException menyertakan
            // binding SQL (password hash) di message sehingga credential dapat
            // masuk application log. Laporkan hanya class dan kode error.
            Log::error('Recovery Admin gagal.', [
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);
            $this->error('Recovery gagal: password Admin tidak diubah.');

            return self::FAILURE;
        }

        // Hanya identitas akun yang dicetak; password tidak pernah ditampilkan.
        $this->info(sprintf('Password Admin %s berhasil dipulihkan dan session lamanya dicabut.', $target->username));

        return self::SUCCESS;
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
