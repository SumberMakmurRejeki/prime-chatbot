<?php

namespace App\Http\Middleware;

use App\Services\Auth\PrimeAuthService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
    ) {}

    /**
     * The isolated root template for Inertia responses; legacy Blade pages keep their own layout.
     *
     * @var string
     */
    protected $rootView = 'spa';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Siapkan state Inertia untuk respons yang dibuat sebelum middleware ini
     * berjalan pada rute, misalnya penolakan akses dari EnsurePrimeRole.
     *
     * Version, shared props, dan root view tetap dibaca dari sumber yang
     * sama dengan request Inertia biasa sehingga halaman penolakan tidak
     * memakai view atau props default framework.
     */
    public function prepareInertia(Request $request): void
    {
        Inertia::version(fn () => $this->version($request));
        Inertia::share($this->share($request));
        Inertia::setRootView($this->rootView($request));
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Flash dibaca dari session agar pesan sukses/gagal hasil redirect
        // mutation (mis. pengelolaan user) tampil konsisten di halaman Vue.
        // Kunci legacy flash_success/flash_error tetap dibaca agar kontrak
        // redirect existing tidak perlu diubah pemanggilnya.
        $flashSuccess = $request->session()->get('flash_success')
            ?? $request->session()->get('success');
        $flashError = $request->session()->get('flash_error')
            ?? $request->session()->get('error');

        // Old input hanya field non-rahasia yang aman diisi ulang setelah
        // validasi gagal. Password dan field sensitif lain tidak pernah
        // dibagikan ke props halaman.
        $oldInput = $request->session()->getOldInput() ?? [];

        $shared = [
            ...parent::share($request),
            'auth' => [
                'name' => $this->primeAuth->name($request),
                'role' => $this->primeAuth->role($request),
            ],
        ];

        // Nama route dibaca langsung dari route aktif agar penolakan akses
        // yang dibangun sebelum middleware ini tetap dapat berbagi props
        // tanpa bergantung pada objek Route lengkap.
        $routeName = $request->route()?->getName();

        if (in_array($routeName, ['login', 'settings-users.index'], true)) {
            $shared += [
                'actorName' => $this->primeAuth->name($request),
                'role' => $this->primeAuth->role($request),
                'flash' => [
                    'success' => is_string($flashSuccess) ? $flashSuccess : null,
                    'error' => is_string($flashError) ? $flashError : null,
                ],
                'old' => [
                    'username' => is_string($oldInput['username'] ?? null) ? $oldInput['username'] : null,
                    'guest_name' => is_string($oldInput['guest_name'] ?? null) ? $oldInput['guest_name'] : null,
                ],
            ];
        }

        return $shared;
    }
}
