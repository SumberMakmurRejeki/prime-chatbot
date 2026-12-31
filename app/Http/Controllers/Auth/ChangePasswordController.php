<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Responses\Auth\LoginResponse;
use App\Models\User;
use App\Services\Auth\AccountSessionRevoker;
use App\Services\Auth\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Mengganti password sementara menjadi password permanen oleh pemilik akun.
 *
 * Seluruh keputusan lifecycle diperiksa ulang terhadap record User yang
 * terkunci di dalam transaction: status aktif, versi session, flag wajib
 * ganti, expiry, dan hash credential saat ini. Password baru disimpan
 * melalui cast `hashed`, flag dan expiry dibersihkan, seluruh session lama
 * dicabut melalui AccountSessionRevoker, lalu session pengguna saat ini
 * diregenerasi dengan snapshot versi baru setelah commit. Timestamp awal
 * session Operator tidak diubah sehingga batas absolut 480 menit tidak
 * bertambah oleh penggantian password.
 */
class ChangePasswordController extends Controller
{
    public function __construct(
        protected AccountSessionRevoker $sessionRevoker,
        protected ActivityLogService $activityLog,
        protected LoginResponse $loginResponse,
    ) {}

    public function edit(Request $request): InertiaResponse
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Auth/ChangePassword', [
            'actorName' => $user->name,
            'role' => $user->role,
        ]);
    }

    public function update(ChangePasswordRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $user = DB::transaction(function () use ($request, $validated): User {
            /** @var User $user */
            $user = Auth::user();

            // Kunci record terlebih dahulu agar pemeriksaan status, versi,
            // dan expiry tidak berubah oleh tindakan lifecycle bersamaan.
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            $this->ensureCanChangePassword($request, $locked);

            // Periksa credential saat ini terhadap hash record tergunci
            // sebagai pemeriksaan ulang setelah lock diperoleh.
            if (! Hash::check((string) $validated['current_password'], (string) $locked->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'Password sementara tidak sesuai.',
                ]);
            }

            if (Hash::check((string) $validated['password'], (string) $locked->password)) {
                throw ValidationException::withMessages([
                    'password' => 'Password baru harus berbeda dari password sementara.',
                ]);
            }

            $locked->forceFill([
                'password' => $validated['password'],
                'must_change_password' => false,
                'temporary_password_expires_at' => null,
            ])->saveOrFail();

            $this->sessionRevoker->revoke($locked);

            $this->activityLog->log(
                request: $request,
                moduleName: 'auth',
                action: 'password_changed',
                description: sprintf('Pengguna %s mengganti password sementara.', $locked->username),
                tableName: 'users',
                recordId: $locked->id,
                oldValues: ['must_change_password' => true],
                newValues: ['must_change_password' => false],
            );

            return $locked;
        });

        $request->session()->regenerate();
        $request->session()->put(
            'auth_session_version',
            (int) $user->auth_session_version,
        );

        return redirect()->away($this->finalDestination($request, $user));
    }

    /**
     * Pastikan record tergunci masih memenuhi syarat ganti password.
     *
     * Kegagalan pemeriksaan sesi mentah dilempar sebagai pelanggaran
     * validasi umum sebelum controller; kegagalan di sini menandakan
     * perubahan bersamaan dan ditolak dengan pesan yang sama agar tidak
     * membocorkan status akun.
     */
    private function ensureCanChangePassword(Request $request, User $user): void
    {
        $sessionVersion = $request->session()->get('auth_session_version');
        $temporaryIsValid = $user->must_change_password
            && ($user->temporary_password_expires_at?->isFuture() ?? false);

        if (! $user->is_active
            || ! is_int($sessionVersion)
            || $sessionVersion !== (int) $user->auth_session_version
            || ! $temporaryIsValid) {
            throw ValidationException::withMessages([
                'password' => 'Sesi telah berakhir. Silakan login kembali.',
            ]);
        }
    }

    /**
     * Pilih tujuan akhir berdasarkan role dan tujuan QR yang tervalidasi.
     *
     * Tujuan QR yang tersimpan selalu dikonsumsi tepat sekali agar tidak
     * terbawa ke sesi berikutnya. LoginResponse tetap menjadi satu-satunya
     * validator URL internal dan ketersediaan mesin; tujuan yang tidak lagi
     * sah diganti default role.
     */
    private function finalDestination(Request $request, User $user): string
    {
        $validatedRedirect = $request->session()->pull('validated_redirect_to');

        if (in_array($user->role, ['admin', 'operator'], true)) {
            $destination = $this->loginResponse->validatedMachineDestination(
                $validatedRedirect,
                $request,
            );

            if ($destination !== null) {
                return $destination;
            }
        }

        return $user->role === 'admin'
            ? route('dashboard')
            : route('machine-access');
    }
}
