<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Mencabut validitas seluruh session lama milik satu akun.
 *
 * Mekanisme utama adalah menaikkan `auth_session_version`: login menyimpan
 * snapshot versi ke dalam session, dan EnsurePrimeAuthenticated membandingkan
 * snapshot tersebut dengan versi terbaru pada setiap protected request.
 * Kenaikan versi karenanya mencabut session lama termasuk session yang
 * dihidupkan kembali oleh recaller cookie, tanpa bergantung pada driver
 * session. Penghapusan record session pada driver database hanya pembersihan
 * tambahan, bukan satu-satunya mekanisme revocation.
 *
 * Service ini harus dipanggil di dalam database transaction yang sudah
 * mengunci record User dengan lockForUpdate, agar dua tindakan lifecycle
 * yang berjalan bersamaan menaikkan versi secara konsisten dan tidak ada
 * snapshot versi baru yang lolos dengan nilai usang.
 */
class AccountSessionRevoker
{
    /**
     * Naikkan versi session akun dan kosongkan remember token.
     *
     * Recall token dikosongkan agar remember cookie lama tidak dapat
     * membangun session baru yang tampak valid. Kenaikan versi tetap menjadi
     * pertahanan utama apabila cookie lama masih diterima guard.
     */
    public function revoke(User $user): void
    {
        $user->forceFill([
            'auth_session_version' => (int) $user->auth_session_version + 1,
            'remember_token' => null,
        ])->saveOrFail();

        $this->deleteDatabaseSessions($user->id);
    }

    /**
     * Hapus record session target apabila driver session adalah database.
     *
     * Driver lain (file, array, cookie) tidak memiliki record yang dapat
     * dihapus berdasarkan user_id secara andal, sehingga cleanup ini
     * dilewati; validitas tetap ditentukan oleh perbandingan versi.
     */
    private function deleteDatabaseSessions(int $userId): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->delete();
    }
}
