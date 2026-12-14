<?php

use App\Http\Middleware\EnsureOperatorSessionLifetime;
use App\Http\Middleware\EnsurePrimeAuthenticated;
use App\Http\Middleware\EnsurePrimeRole;
use App\Http\Middleware\RedirectIfPrimeAuthenticated;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SecurityHeaders::class);

        $middleware->alias([
            'prime.auth' => EnsurePrimeAuthenticated::class,
            'prime.guest' => RedirectIfPrimeAuthenticated::class,
            'prime.role' => EnsurePrimeRole::class,
            'prime.operator.session' => EnsureOperatorSessionLifetime::class,
        ]);

        // Urutan priority native wajib menempatkan pemeriksaan batas PRIME
        // sebelum SubstituteBindings. Tanpa urutan ini, binding route model
        // yang gagal menghasilkan 404 sebelum autentikasi, lifecycle akun,
        // lifetime Operator, dan role diperiksa sehingga keberadaan
        // resource terungkap kepada pengguna yang tidak berhak.
        //
        // Kerangka Laravel menerapkan prepend berdasarkan nilai anchor
        // masing-masing. Karena itu target PRIME yang ingin lebih dulu
        // ditancapkan langsung sebelum SubstituteBindings, lalu target yang
        // ingin berikutnya ditancapkan sebelum target pertama tersebut.
        // Hasil akhirnya mempertahankan urutan session bawaan framework,
        // kemudian autentikasi, lifetime Operator, dan role, baru binding.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EnsurePrimeRole::class,
        );
        $middleware->prependToPriorityList(
            before: EnsurePrimeRole::class,
            prepend: EnsureOperatorSessionLifetime::class,
        );
        $middleware->prependToPriorityList(
            before: EnsureOperatorSessionLifetime::class,
            prepend: EnsurePrimeAuthenticated::class,
        );
        // Redirect tamu untuk halaman login juga berjalan sebelum binding
        // agar pengguna yang sudah masuk tidak bergantung pada route model
        // untuk berpindah ke tujuan role-nya.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: RedirectIfPrimeAuthenticated::class,
        );

        $middleware->redirectGuestsTo(fn (Request $request) => route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash([
            'credential',
            'password',
            'password_confirmation',
            'current_password',
            'new_password',
            'new_password_confirmation',
            'admin_password',
            'temporary_password',
        ]);
    })->create();
