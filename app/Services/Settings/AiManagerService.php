<?php

namespace App\Services\Settings;

use App\Models\User;
use App\Services\Auth\ActivityLogService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AiManagerService
{
    public function __construct(
        protected ActivityLogService $activityLog,
    ) {}

    public function grant(Request $request, int $userId, bool $recovery = false): void
    {
        $this->ensureDatabaseSessions();

        DB::transaction(function () use ($request, $userId, $recovery): void {
            $this->lockActiveAdmins();
            $target = User::query()->lockForUpdate()->find($userId);

            if (! $target) {
                throw ValidationException::withMessages(['user' => 'Pilih Admin aktif yang tersedia.']);
            }

            $this->grantWithinTransaction($request, $target, $recovery);
        });
    }

    /**
     * Berikan kapabilitas Pengelola AI di dalam transaksi pemanggil.
     *
     * Pemanggil wajib sudah membuka transaksi pada koneksi default dan
     * mengunci seluruh Admin aktif (urutan id) serta record target dengan
     * lockForUpdate. Dengan begitu perubahan akun dan perubahan kapabilitas
     * yang dilakukan bersamaan berbagi satu urutan lock dan satu boundary
     * transaksi; tidak ada transaksi bersarang dengan urutan berlawanan.
     * Penghapusan session memakai koneksi session terkonfigurasi — apabila
     * koneksi itu berbeda dari koneksi default, penghapusan tersebut tidak
     * ikut ter-rollback oleh transaksi ini.
     */
    public function grantWithinTransaction(Request $request, User $target, bool $recovery = false): void
    {
        $this->ensureDatabaseSessions();

        if ($target->role !== 'admin' || ! $target->is_active) {
            throw ValidationException::withMessages(['user' => 'Pilih Admin aktif yang tersedia.']);
        }

        $wasManager = (bool) $target->manage_ai;
        $target->forceFill(['manage_ai' => true])->save();
        $this->deleteSessions($target->id);
        $this->activityLog->log(
            request: $request,
            moduleName: 'ai_manager',
            action: $recovery ? 'recovery_grant' : 'grant',
            description: 'Perubahan akses Pengelola AI.',
            tableName: 'users',
            recordId: $target->id,
            oldValues: ['manage_ai' => $wasManager],
            newValues: ['manage_ai' => true],
        );
    }

    public function revoke(Request $request, int $userId): bool
    {
        $this->ensureDatabaseSessions();
        $actorId = Auth::id();

        return DB::transaction(function () use ($request, $userId, $actorId): bool {
            $lockedActiveAdmins = $this->lockActiveAdmins();
            $target = User::query()->lockForUpdate()->find($userId);

            if (! $target) {
                throw ValidationException::withMessages(['user' => 'Pengelola AI tidak ditemukan.']);
            }

            $this->revokeWithinTransaction($request, $target, $lockedActiveAdmins);

            return (int) $target->id === (int) $actorId;
        });
    }

    /**
     * Cabut kapabilitas Pengelola AI di dalam transaksi pemanggil.
     *
     * $lockedActiveAdmins adalah kumpulan Admin aktif yang sudah dikunci
     * oleh pemanggil dalam transaksi yang sama; pengelola AI terakhir
     * ditentukan dari kumpulan terkunci tersebut agar tidak dapat dilewati
     * oleh dua transaksi bersamaan.
     *
     * @return bool true apabila target adalah aktor yang sedang login
     */
    public function revokeWithinTransaction(Request $request, User $target, Collection $lockedActiveAdmins): bool
    {
        $this->ensureDatabaseSessions();

        if (! $target->manage_ai) {
            throw ValidationException::withMessages(['user' => 'Pengelola AI tidak ditemukan.']);
        }

        $anotherManagerRemains = $lockedActiveAdmins->contains(
            fn (User $manager): bool => $manager->id !== $target->id && (bool) $manager->manage_ai,
        );

        if (! $anotherManagerRemains) {
            throw ValidationException::withMessages(['user' => 'Akses Pengelola AI terakhir tidak dapat dicabut.']);
        }

        $target->forceFill(['manage_ai' => false])->save();
        $this->deleteSessions($target->id);
        $this->activityLog->log(
            request: $request,
            moduleName: 'ai_manager',
            action: 'revoke',
            description: 'Perubahan akses Pengelola AI.',
            tableName: 'users',
            recordId: $target->id,
            oldValues: ['manage_ai' => true],
            newValues: ['manage_ai' => false],
        );

        return (int) $target->id === (int) Auth::id();
    }

    /**
     * Kunci seluruh Admin aktif dengan urutan id yang konsisten.
     *
     * Urutan ini sama dengan UserSettingService::lockActiveAdmins(), sehingga
     * transaksi Pengaturan User dan transaksi grant/revoke Pengelola AI tidak
     * pernah mengambil lock dalam urutan berlawanan. Kumpulan Admin aktif
     * mencakup seluruh Pengelola AI aktif yang sah (Admin + manage_ai),
     * sehingga perlindungan Pengelola AI terakhir tetap dapat ditentukan
     * dari kumpulan yang terkunci.
     *
     * @return Collection<int, User>
     */
    protected function lockActiveAdmins(): Collection
    {
        return User::query()
            ->where('role', 'admin')
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'manage_ai']);
    }

    protected function deleteSessions(int $userId): void
    {
        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->delete();
    }

    protected function ensureDatabaseSessions(): void
    {
        if (config('session.driver') !== 'database') {
            throw ValidationException::withMessages([
                'session' => 'Perubahan akses AI memerlukan session driver database agar sesi lama dapat dicabut.',
            ]);
        }
    }
}
