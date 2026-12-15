<?php

namespace App\Providers;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Responses\Auth\LoginResponse as PrimeLoginResponse;
use App\Services\Auth\ActivityLogService;
use Closure;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\LockoutResponse as LockoutResponseContract;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;
use Laravel\Fortify\Http\Responses\LockoutResponse;
use Laravel\Fortify\LoginRateLimiter;

/**
 * Integration boundary antara Fortify dan aturan bisnis PRIME.
 *
 * Provider ini hanya menentukan cara Fortify memvalidasi credential akun
 * dan response suksesnya. Pipeline native Fortify tetap menjalankan
 * throttle, attempt, dan persiapan session; provider tidak membuat
 * pipeline atau mekanisme authentication kedua.
 */
class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register layanan yang diperlukan sebelum provider lain boot.
     *
     * Route bawaan Fortify tidak dimuat karena route login dan logout
     * existing tetap dimiliki aplikasi. Tanpa ini, Fortify akan
     * mendaftarkan POST /login dan POST /logout kedua dengan nama route
     * yang sama dan melewati kontrak GuestSession aplikasi.
     */
    public function register(): void
    {
        Fortify::ignoreRoutes();

        $this->app->bind(LoginResponse::class, PrimeLoginResponse::class);

        // Binding ini memastikan instance yang dibuat container untuk
        // request Fortify adalah request aplikasi (trim username,
        // max:50, pesan Indonesia), bukan request bawaan Fortify.
        $this->app->bind(FortifyLoginRequest::class, LoginRequest::class);
    }

    /**
     * Konfigurasikan pipeline login dan pesan kegagalan generik.
     *
     * Fortify 1.45 tidak menyediakan extension point kredensial tambahan,
     * jadi pipeline resmi `authenticateThrough` dipakai dengan pipe
     * attempt yang memanggil guard native. Urutan pipe sama persis dengan
     * pipeline default Fortify (throttle, attempt, prepare session),
     * hanya attempt-nya yang memakai kredensial tambahan `is_active`.
     */
    public function boot(): void
    {
        // Provider Fortify vendor mendaftarkan binding response-nya
        // sebagai singleton di register(), dan provider package
        // diregistrasi setelah provider aplikasi. Binding aplikasi
        // karena itu didaftarkan ulang di sini (boot berjalan setelah
        // semua register selesai) agar LoginResponse dan LockoutResponse
        // PRIME yang dipakai pipeline, bukan response bawaan Fortify.
        $this->app->instance(LoginResponse::class, $this->app->make(PrimeLoginResponse::class));
        $this->app->instance(
            LockoutResponseContract::class,
            $this->app->make(LockoutResponse::class),
        );

        Fortify::authenticateThrough(fn (): array => [
            EnsureLoginIsNotThrottled::class,
            function (Request $request, Closure $next) {
                $guard = $this->app->make(StatefulGuard::class);

                // Satu-satunya pemanggilan login guard pada jalur ini:
                // attemptWhen menjalankan retrieve + validate + rehash +
                // login + events + timebox native secara atomik, dengan
                // callback is_active sebagai syarat tambahan. Tidak ada
                // guard->login() kedua setelah pipe ini berhasil.
                $authenticated = $guard->attemptWhen(
                    [
                        Fortify::username() => $request->input(Fortify::username()),
                        'password' => $request->input('password'),
                        'is_active' => true,
                    ],
                    // Password sementara yang kedaluwarsa tidak boleh membuat
                    // sesi baru meskipun password dan status akun benar.
                    fn ($user): bool => (bool) $user->is_active
                        && (! $user->must_change_password
                            || ($user->temporary_password_expires_at?->isFuture() ?? false)),
                    false,
                );

                if (! $authenticated) {
                    // Catat satu event login gagal anonim dengan teks tetap.
                    // Tidak ada identifier akun, password, credential, atau
                    // raw request yang direkam; rate limiter dan respons
                    // existing tetap persis sama.
                    try {
                        // Jalur anonim eksplisit: actor selalu guest dengan
                        // user_id/guest_session_id/snapshot null, tidak
                        // pernah menyimpulkan identitas dari request.
                        $this->app->make(ActivityLogService::class)->logAnonymousLoginFailure($request);
                    } catch (\Throwable) {
                        // Kegagalan penulisan log tidak boleh mengubah
                        // respons login atau melewati throttle existing.
                    }

                    $this->app->make(LoginRateLimiter::class)->increment($request);
                    throw ValidationException::withMessages([
                        Fortify::username() => [trans('auth.failed')],
                    ]);
                }

                return $next($request);
            },
            PrepareAuthenticatedSession::class,
        ]);

        // Pesan auth.failed dan auth.throttle bawaan berbahasa Inggris.
        // Override hanya dua baris ini agar kontrak pesan login existing
        // tetap Bahasa Indonesia tanpa mengubah file bahasa framework.
        app('translator')->addLines([
            'auth.failed' => 'Username atau password tidak valid.',
            'auth.throttle' => 'Terlalu banyak percobaan login. Silakan coba lagi dalam :seconds detik.',
        ], app()->getLocale());
    }
}
