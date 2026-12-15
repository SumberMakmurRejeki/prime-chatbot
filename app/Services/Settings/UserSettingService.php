<?php

namespace App\Services\Settings;

use App\Models\User;
use App\Services\Auth\AccountSessionRevoker;
use App\Services\Auth\ActivityLogService;
use App\Services\Auth\TemporaryPasswordIssuer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserSettingService
{
    public function __construct(
        protected ActivityLogService $activityLog,
        protected TemporaryPasswordIssuer $temporaryPasswords,
        protected AccountSessionRevoker $sessionRevoker,
        protected ?AiManagerService $aiManagers = null,
    ) {}

    /**
     * @return array{temporary_password: string, expires_at: string}
     */
    public function create(Request $request, array $payload): array
    {
        // Simpan akun dan audit dalam satu transaksi agar password tidak
        // ditampilkan apabila pencatatan akun gagal.
        return DB::transaction(function () use ($request, $payload): array {
            $user = new User($this->normalizeUpsertPayload($payload));
            $temporaryPassword = $this->temporaryPasswords->issue($user);

            $this->activityLog->log(
                request: $request,
                moduleName: 'pengaturan_user',
                action: 'create',
                description: sprintf('Tambah user %s', $user->username),
                tableName: 'users',
                recordId: $user->id,
                newValues: $user->only(['name', 'username', 'role', 'is_active']),
            );

            return [
                'temporary_password' => $temporaryPassword,
                'expires_at' => $user->temporary_password_expires_at->toIso8601String(),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{found: bool, self_revoked?: bool}
     */
    public function update(Request $request, int $userId, array $payload): array
    {
        return DB::transaction(function () use ($request, $userId, $payload): array {
            // Kunci kumpulan Admin aktif lebih dahulu dengan urutan id yang
            // konsisten agar perlindungan Admin terakhir tidak dapat
            // dilewati oleh dua transaksi bersamaan.
            $activeAdmins = $this->lockActiveAdmins();

            $user = $this->findManagedUser($userId, true);

            if (! $user) {
                return ['found' => false];
            }

            // Perubahan kapabilitas AI yang eksplisit dikirim dan berbeda dari
            // nilai efektif target; pengiriman tanpa perubahan bukan perubahan.
            // Nilai efektif dihitung dari role hasil update agar Operator tidak
            // pernah memperoleh kapabilitas melalui jalur ini.
            $requestedCapability = array_key_exists('manage_ai', $payload)
                ? (bool) $payload['manage_ai']
                : null;
            $normalized = $this->normalizeUpsertPayload($payload);
            $effectiveCapability = $user->role === 'admin' && $user->manage_ai;
            $resolvedCapability = $normalized['role'] === 'admin'
                ? ($requestedCapability ?? $effectiveCapability)
                : false;
            $capabilityChanged = $resolvedCapability !== $effectiveCapability;

            if ($capabilityChanged) {
                // Pemeriksaan ulang di dalam transaksi terhadap record aktor
                // yang terkunci dilakukan sebelum akun disimpan, mengikuti
                // pola resetPassword: izin dan password dinilai dari baris
                // terbaru sebelum perubahan role/status aktor itu sendiri
                // diterapkan, sehingga self-demote/self-deactivate+revoke
                // oleh Pengelola AI yang berwenang tetap dapat dinilai.
                $actor = $this->lockedActiveActor($request);

                if (! $actor->can('manage_ai')) {
                    throw ValidationException::withMessages([
                        'manage_ai' => 'Hanya Pengelola AI yang dapat mengubah hak akses mengelola AI.',
                    ]);
                }

                if (! Hash::check((string) ($payload['current_password'] ?? ''), (string) $actor->password)) {
                    throw ValidationException::withMessages([
                        'current_password' => 'Password saat ini wajib diisi untuk mengubah hak akses mengelola AI.',
                    ]);
                }
            }

            if ($user->manage_ai && ! $capabilityChanged && (
                array_key_exists('username', $payload) && strtolower(trim((string) $payload['username'])) !== $user->username
                || ($payload['role'] ?? $user->role) !== $user->role
                || (bool) ($payload['is_active'] ?? $user->is_active) !== $user->is_active
            )) {
                throw ValidationException::withMessages([
                    'user' => 'Username, role, dan status akun Pengelola AI tidak dapat diubah melalui Pengaturan User.',
                ]);
            }

            $losesActiveAdmin = $user->role === 'admin'
                && $user->is_active
                && ($normalized['role'] !== 'admin' || ! $normalized['is_active']);

            if ($losesActiveAdmin) {
                $this->guardLastActiveAdmin($activeAdmins, $user);
            }

            $oldValues = $user->only(['name', 'username', 'role', 'is_active']);
            $privilegeReduced = $normalized['role'] !== $user->role
                || (! $normalized['is_active'] && $user->is_active);

            $user->fill($normalized);
            $user->save();

            if ($privilegeReduced) {
                $this->sessionRevoker->revoke($user);
            }

            // Terapkan perubahan kapabilitas dengan service existing di dalam
            // transaksi akun yang sama. Audit grant/revoke ditulis satu kali
            // oleh AiManagerService; audit akun di bawah tidak mencatat
            // manage_ai sehingga tidak terjadi audit duplikat atas kapabilitas.
            $selfRevoked = false;

            if ($capabilityChanged) {
                $aiManagers = $this->aiManagers ??= app(AiManagerService::class);

                if ($resolvedCapability) {
                    $aiManagers->grantWithinTransaction($request, $user);
                } else {
                    $selfRevoked = $aiManagers->revokeWithinTransaction($request, $user, $activeAdmins);
                }
            }

            $this->activityLog->log(
                request: $request,
                moduleName: 'pengaturan_user',
                action: 'update',
                description: sprintf('Edit user %s', $user->username),
                tableName: 'users',
                recordId: $user->id,
                oldValues: $oldValues,
                newValues: $user->only(['name', 'username', 'role', 'is_active']),
            );

            return ['found' => true, 'self_revoked' => $selfRevoked];
        });
    }

    /**
     * Terbitkan password sementara baru untuk akun target.
     *
     * Admin yang melakukan tindakan sudah dikonfirmasi credential-nya oleh
     * ResetUserSettingPasswordRequest. Password sementara diterbitkan ulang
     * melalui TemporaryPasswordIssuer, seluruh session lama target dicabut,
     * dan plaintext hanya dikembalikan setelah transaksi commit berhasil.
     *
     * @param  array<string, mixed>  $payload
     * @return array{found: bool, temporary_password?: string, expires_at?: string}
     */
    public function resetPassword(Request $request, int $userId, array $payload): array
    {
        return DB::transaction(function () use ($request, $userId, $payload): array {
            // Ambil kunci kumpulan Admin aktif lebih dahulu agar urutan lock
            // konsisten dengan update/deactivate/delete dan tidak deadlock
            // antar dua Admin yang saling me-reset secara bersamaan.
            $this->lockActiveAdmins();
            $actor = $this->lockedActiveActor($request);
            $user = $this->findManagedUser($userId, true);
            $this->guardProtectedManager($user);

            if (! $user) {
                return ['found' => false];
            }

            // Periksa ulang credential actor terhadap record tergunci agar
            // perubahan password bersamaan tidak membuka jalur reset.
            if (! Hash::check((string) ($payload['admin_password'] ?? ''), (string) $actor->password)) {
                throw ValidationException::withMessages([
                    'admin_password' => 'Password Anda tidak sesuai.',
                ]);
            }

            $temporaryPassword = $this->temporaryPasswords->issue($user);
            $this->sessionRevoker->revoke($user);

            $this->activityLog->log(
                request: $request,
                moduleName: 'pengaturan_user',
                action: 'reset_password',
                description: sprintf('Reset password user %s', $user->username),
                tableName: 'users',
                recordId: $user->id,
            );

            return [
                'found' => true,
                'temporary_password' => $temporaryPassword,
                'expires_at' => $user->temporary_password_expires_at->toIso8601String(),
            ];
        });
    }

    /**
     * @return array{found: bool}
     */
    public function deactivate(Request $request, int $userId): array
    {
        return DB::transaction(function () use ($request, $userId): array {
            $activeAdmins = $this->lockActiveAdmins();

            $user = $this->findManagedUser($userId, true);
            $this->guardProtectedManager($user);

            if (! $user) {
                return ['found' => false];
            }

            if ($user->role === 'admin' && $user->is_active) {
                $this->guardLastActiveAdmin($activeAdmins, $user);
            }

            $oldValues = $user->only(['name', 'username', 'role', 'is_active']);
            $user->forceFill(['is_active' => false])->save();
            $this->sessionRevoker->revoke($user);
            $this->activityLog->log(
                request: $request,
                moduleName: 'pengaturan_user',
                action: 'deactivate',
                description: sprintf('Nonaktifkan user %s', $user->username),
                tableName: 'users',
                recordId: $user->id,
                oldValues: $oldValues,
                newValues: $user->only(['name', 'username', 'role', 'is_active']),
            );

            return ['found' => true];
        });
    }

    /**
     * @return array{found: bool}
     */
    public function activate(Request $request, int $userId): array
    {
        return DB::transaction(function () use ($request, $userId): array {
            $user = $this->findManagedUser($userId, true);
            $this->guardProtectedManager($user);

            if (! $user) {
                return ['found' => false];
            }

            $oldValues = $user->only(['name', 'username', 'role', 'is_active']);
            $user->forceFill(['is_active' => true])->save();
            $this->activityLog->log(
                request: $request,
                moduleName: 'pengaturan_user',
                action: 'activate',
                description: sprintf('Aktifkan user %s', $user->username),
                tableName: 'users',
                recordId: $user->id,
                oldValues: $oldValues,
                newValues: $user->only(['name', 'username', 'role', 'is_active']),
            );

            return ['found' => true];
        });
    }

    /**
     * @return array{found: bool}
     */
    public function delete(Request $request, int $userId): array
    {
        return DB::transaction(function () use ($request, $userId): array {
            $activeAdmins = $this->lockActiveAdmins();

            $user = $this->findManagedUser($userId, true);
            $this->guardProtectedManager($user);

            if (! $user) {
                return ['found' => false];
            }

            if ($user->role === 'admin' && $user->is_active) {
                $this->guardLastActiveAdmin($activeAdmins, $user);
            }

            if ($user->conversations()->exists()) {
                throw ValidationException::withMessages([
                    'user' => 'Akun tidak dapat dihapus karena masih memiliki riwayat percakapan Assistant. Nonaktifkan akun jika aksesnya perlu dihentikan.',
                ]);
            }

            $oldValues = $user->only(['name', 'username', 'role', 'is_active']);
            $recordId = $user->id;
            $username = $user->username;
            $this->sessionRevoker->revoke($user);
            $this->activityLog->log(
                request: $request,
                moduleName: 'pengaturan_user',
                action: 'delete',
                description: sprintf('Delete user %s', $username),
                tableName: 'users',
                recordId: $recordId,
                oldValues: $oldValues,
            );
            $user->forceDelete();

            return ['found' => true];
        });
    }

    protected function guardProtectedManager(?User $user): void
    {
        if ($user?->manage_ai) {
            throw ValidationException::withMessages([
                'user' => 'Akun Pengelola AI tidak dapat diubah melalui Pengaturan User.',
            ]);
        }
    }

    /**
     * Kunci kumpulan Admin aktif dengan urutan yang konsisten.
     *
     * Urutan lock berdasarkan id mencegah dua transaksi lifecycle mengambil
     * lock dengan urutan berbeda dan melewati perlindungan Admin terakhir.
     *
     * @return Collection<int, User>
     */
    protected function lockActiveAdmins(): Collection
    {
        // manage_ai ikut diproyeksikan karena kumpulan ini juga dipakai
        // jalur revoke terpadu untuk menentukan Pengelola AI terakhir.
        return User::query()
            ->where('role', 'admin')
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'manage_ai']);
    }

    /**
     * Tolak tindakan apabila target adalah satu-satunya Admin aktif.
     *
     * @param  Collection<int, User>  $activeAdmins
     */
    protected function guardLastActiveAdmin(Collection $activeAdmins, User $target): void
    {
        $remaining = $activeAdmins->contains(
            fn (User $admin): bool => $admin->id !== $target->id,
        );

        if (! $remaining) {
            throw ValidationException::withMessages([
                'user' => 'Minimal satu Admin harus tetap aktif.',
            ]);
        }
    }

    /**
     * Ambil actor Admin aktif dengan record terkunci di dalam transaksi.
     */
    protected function lockedActiveActor(Request $request): User
    {
        $actorId = Auth::id();

        $actor = $actorId === null
            ? null
            : User::query()->lockForUpdate()->find($actorId);

        if (! $actor || $actor->role !== 'admin' || ! $actor->is_active) {
            throw ValidationException::withMessages([
                'admin_password' => 'Password Anda tidak sesuai.',
            ]);
        }

        return $actor;
    }

    protected function findManagedUser(int $userId, bool $lock = false): ?User
    {
        $query = User::query()
            ->whereKey($userId)
            ->whereIn('role', ['admin', 'operator']);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function normalizeUpsertPayload(array $payload): array
    {
        return [
            'name' => trim((string) ($payload['name'] ?? '')),
            'username' => strtolower(trim((string) ($payload['username'] ?? ''))),
            'role' => strtolower(trim((string) ($payload['role'] ?? ''))),
            'is_active' => (bool) ($payload['is_active'] ?? true),
        ];
    }
}
