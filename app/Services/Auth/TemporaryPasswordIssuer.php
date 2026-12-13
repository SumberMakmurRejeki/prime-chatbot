<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

/**
 * Menerbitkan password sementara untuk akun yang dibuat Admin.
 *
 * Password sementara berupa 12 karakter acak, berlaku 24 jam, disimpan
 * sebagai hash melalui cast `password` pada User, dan wajib diganti saat
 * login pertama. Plaintext hanya dikembalikan setelah persistensi berhasil;
 * kegagalan penyimpanan tidak pernah menghasilkan plaintext kepada pemanggil
 * dan tidak ada credential yang ditulis ke log, session, cache, queue,
 * maupun Activity Log.
 *
 * Service ini dipakai ulang oleh alur reset password pada assignment B2.
 */
class TemporaryPasswordIssuer
{
    private const PASSWORD_LENGTH = 12;

    private const LIFETIME_HOURS = 24;

    private const MAX_GENERATION_ATTEMPTS = 5;

    /**
     * Menyimpan password sementara dan lifecycle-nya secara atomik.
     *
     * @param  User  $user  Akun baru yang belum tersimpan maupun akun tersimpan yang menerima password sementara.
     * @return string Password sementara plaintext untuk ditampilkan satu kali.
     *
     * @throws RuntimeException Apabila penyimpanan gagal atau password acak
     *                          tidak memenuhi policy.
     */
    public function issue(User $user): string
    {
        $temporaryPassword = $this->generateCompliantPassword($user);

        // QueryException dapat menyertakan binding hash dalam pesan SQL;
        // jangan teruskan exception tersebut ke application log.
        try {
            $saved = $user->forceFill([
                'password' => $temporaryPassword,
                'must_change_password' => true,
                'temporary_password_expires_at' => now()->addHours(self::LIFETIME_HOURS),
                'remember_token' => null,
            ])->save();
        } catch (QueryException) {
            throw new RuntimeException('Gagal menyimpan password sementara.');
        }

        if (! $saved) {
            throw new RuntimeException('Gagal menyimpan password sementara.');
        }

        return $temporaryPassword;
    }

    /**
     * Menghasilkan password acak yang lolos policy yang sama dengan password manual.
     *
     * Str::password tidak menghasilkan whitespace dan panjangnya tepat 12
     * karakter. Pemeriksaan policy dipertahankan agar generator tidak
     * menghasilkan password yang sama dengan username atau password umum.
     */
    private function generateCompliantPassword(User $user): string
    {
        for ($attempt = 0; $attempt < self::MAX_GENERATION_ATTEMPTS; $attempt++) {
            $candidate = Str::password(self::PASSWORD_LENGTH);

            // Policy yang sama dengan pemanggil password permanen; panjang 12
            // karakter otomatis memenuhi Password::min(8).
            $passesPolicy = Validator::make(
                ['password' => $candidate],
                ['password' => [Password::min(8), new AccountPassword($user->username)]],
            )->passes();

            if ($passesPolicy) {
                return $candidate;
            }
        }

        throw new RuntimeException('Gagal menghasilkan password sementara yang memenuhi policy.');
    }
}
