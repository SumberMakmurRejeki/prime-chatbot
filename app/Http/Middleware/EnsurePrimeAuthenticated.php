<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\PrimeAuthService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsurePrimeAuthenticated
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
    ) {}

    /**
     * Handle an incoming request.
     *
     * Pemeriksaan lifecycle hanya berlaku untuk akun User. Identitas Tamu
     * yang hidup dari GuestSession tetap diteruskan ke pemeriksaan role
     * existing agar alur QR tidak terganggu.
     *
     * Urutan keputusan untuk akun User:
     *
     * 1. Akun nonaktif atau versi session usang/tidak tersedia kehilangan
     *    session secara native, termasuk akses dari recaller cookie lama
     *    yang tidak memiliki snapshot login baru.
     * 2. Akun sementara yang kedaluwarsa atau tanpa expiry kehilangan
     *    session, termasuk session yang dibuat sebelum expiry.
     * 3. Akun sementara yang masih valid hanya dapat membuka route ganti
     *    password dan logout; request bisnis lain ditolak.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->primeAuth->isAuthenticated($request)) {
            // Request JSON memperoleh 401 agar consumer fetch tidak
            // mengikuti redirect HTML atau membocorkan keberadaan
            // resource ber-binding melalui 404; navigasi halaman
            // diarahkan ke login seperti kontrak existing.
            if ($request->expectsJson()) {
                return new JsonResponse(['message' => 'Unauthenticated.'], 401);
            }

            return redirect()->route('login');
        }

        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $user->is_active || ! $this->hasValidSessionVersion($request, $user)) {
            return $this->revokeSession($request);
        }

        if ($user->must_change_password) {
            if (! $this->hasValidTemporaryPassword($user)) {
                return $this->revokeSession($request);
            }

            if (! $request->routeIs(['account.password.*', 'logout'])) {
                return response('Password sementara wajib diganti. Hubungi administrator.', 403);
            }
        }

        return $next($request);
    }

    /**
     * Bandingkan snapshot versi dari session dengan versi akun terbaru.
     *
     * Snapshot hanya ditulis LoginResponse setelah authentication berhasil,
     * sehingga session tanpa snapshot (termasuk yang dibangun dari recaller
     * cookie lama) dinyatakan tidak valid dan harus login ulang.
     */
    private function hasValidSessionVersion(Request $request, User $user): bool
    {
        $sessionVersion = $request->session()->get('auth_session_version');

        return is_int($sessionVersion)
            && $sessionVersion === (int) $user->auth_session_version;
    }

    /**
     * Password sementara hanya sah sebelum batas expiry dibuat.
     *
     * Nilai null tanpa timestamp tidak pernah sah agar akun yang datanya
     * tidak konsisten tidak memperoleh jalur ganti password tanpa batas.
     */
    private function hasValidTemporaryPassword(User $user): bool
    {
        return $user->temporary_password_expires_at?->isFuture() ?? false;
    }

    /**
     * Cabut session saat ini secara native dan kembalikan respons auth.
     *
     * Navigasi halaman diarahkan ke login dengan pesan generik; request
     * JSON memperoleh status 401 agar consumer fetch tidak mengikuti
     * redirect HTML.
     */
    private function revokeSession(Request $request): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return new JsonResponse(['message' => 'Sesi telah berakhir. Silakan login kembali.'], 401);
        }

        return redirect()->route('login')
            ->withErrors(['username' => 'Sesi telah berakhir. Silakan login kembali.']);
    }
}
