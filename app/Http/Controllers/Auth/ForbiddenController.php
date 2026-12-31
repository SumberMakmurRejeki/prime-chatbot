<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\HandleInertiaRequests;
use App\Services\Auth\PrimeAuthService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * Respons tunggal penolakan akses PRIME untuk browser, Inertia, dan JSON.
 *
 * Browser dan klien Inertia memperoleh halaman Vue `Auth/Forbidden` dengan
 * status HTTP 403, sedangkan klien JSON memperoleh payload 403 yang aman.
 * Tujuan tombol ditentukan dari peran sah di server, bukan dari input
 * pengguna, dan microcopy tidak memuat detail izin, peran, atau audit.
 */
class ForbiddenController extends Controller
{
    public const JSON_MESSAGE = 'Anda tidak memiliki izin untuk mengakses fitur ini.';

    public function __construct(
        protected PrimeAuthService $primeAuth,
    ) {}

    /**
     * Tampilkan halaman penolakan akses untuk route /403.
     */
    public function __invoke(Request $request): Response
    {
        return $this->forbiddenResponse($request);
    }

    /**
     * Bangun respons penolakan akses yang dipakai route /403, middleware
     * role, EnsureActiveAdmin, dan Gate manage_ai.
     */
    public function forbiddenResponse(Request $request): Response
    {
        if (! $request->header('X-Inertia') && $request->expectsJson()) {
            return response()->json(['message' => self::JSON_MESSAGE], 403);
        }

        $inertia = app(HandleInertiaRequests::class);
        $inertia->prepareInertia($request);

        // Ikuti lifecycle asset version native: respons 403 yang dibuat
        // sebelum HandleInertiaRequests berjalan tetap memicu reload penuh
        // ketika GET Inertia membawa versi aset lama. Mutasi terlarang tidak
        // pernah diubah menjadi 409.
        if ($request->header(Header::INERTIA)
            && $request->isMethod('GET')
            && $request->header(Header::VERSION, '') !== Inertia::getVersion()) {
            return $inertia->onVersionChange($request, response('', 409));
        }

        $response = Inertia::render('Auth/Forbidden', $this->props($request))
            ->toResponse($request)
            ->setStatusCode(403);

        $response->headers->set('Vary', 'X-Inertia');

        return $response;
    }

    /**
     * Props halaman penolakan ditentukan dari peran pengguna di server.
     *
     * @return array{title: string, message: string, actionLabel: string, actionHref: string}
     */
    private function props(Request $request): array
    {
        [$actionLabel, $actionHref] = match ($this->primeAuth->role($request)) {
            'admin', 'guest' => ['Kembali ke Dashboard', route('dashboard')],
            'operator' => ['Kembali ke Akses Mesin', route('machine-access')],
            default => ['Kembali ke Login', route('login')],
        };

        return [
            'title' => 'Akses tidak diizinkan',
            'message' => 'Anda tidak memiliki izin untuk membuka halaman ini.',
            'actionLabel' => $actionLabel,
            'actionHref' => $actionHref,
        ];
    }
}
