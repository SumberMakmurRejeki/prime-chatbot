<?php

namespace App\Http\Responses\Auth;

use App\Models\User;
use App\Services\Auth\ActivityLogService;
use App\Services\Auth\PrimeAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

/**
 * Response sukses login akun PRIME di dalam pipeline Fortify.
 *
 * Pipeline native Fortify sudah meregenerasi session dan membersihkan
 * limiter sebelum response ini dipanggil. Kelas ini hanya menjalankan
 * efek bisnis existing tepat satu kali: menutup identitas Tamu, mencatat
 * login terakhir, menulis satu Activity Log, menyiapkan penanda awal
 * session Operator, lalu memilih redirect berdasarkan role atau tujuan
 * QR yang sah.
 */
class LoginResponse implements LoginResponseContract
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
        protected ActivityLogService $activityLog,
    ) {}

    /**
     * Tulis efek login existing dan kembalikan redirect yang aman.
     *
     * Tujuan `redirect_to` dari session hanya dihormati apabila berupa
     * URL internal same-origin yang menunjuk ke halaman mesin
     * (`/machines/...`). Nilai lain, termasuk URL eksternal atau path
     * selain halaman mesin, ditolak dan diganti default berdasarkan
     * role pengguna.
     *
     * @param  Request  $request
     */
    public function toResponse($request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->primeAuth->logoutGuest($request);

        $user->forceFill([
            'last_login_at' => now(),
        ])->save();

        $this->activityLog->log(
            request: $request,
            moduleName: 'auth',
            action: 'login',
            description: sprintf('%s login success', $user->role),
            tableName: 'users',
            recordId: $user->id,
        );

        // Simpan snapshot versi session dari akun yang baru lolos
        // authentication. EnsurePrimeAuthenticated membandingkan snapshot
        // ini dengan versi terbaru akun; perubahan versi oleh tindakan
        // lifecycle mencabut session ini pada protected request berikutnya.
        $request->session()->put(
            'auth_session_version',
            (int) $user->auth_session_version,
        );

        if ($user->role === 'operator') {
            $request->session()->put(
                'operator_session_started_at',
                now()->toIso8601String(),
            );
        } else {
            $request->session()->forget('operator_session_started_at');
        }

        $redirectTo = $request->session()->pull('redirect_to');

        $machineUrl = $this->validatedMachineUrl($redirectTo, $request);

        if ($user->must_change_password) {
            // Tujuan QR tervalidasi disimpan dalam bentuk kanonis agar
            // ChangePasswordController tidak membangun validator URL kedua.
            if ($machineUrl !== null) {
                $request->session()->put('validated_redirect_to', $machineUrl);
            }

            return redirect()->route('account.password.edit');
        }

        if ($machineUrl !== null) {
            return redirect()->to($machineUrl);
        }

        return redirect()->route(
            $user->role === 'admin' ? 'dashboard' : 'machine-access',
        );
    }

    /**
     * Validasi redirect_to sebagai URL Machine Profile internal dan
     * kembalikan URL canonical hasil route().
     *
     * Origin harus sama persis dengan request (scheme, host tanpa
     * perbedaan case, dan port termasuk default eksplisit), tanpa
     * userinfo. Path kemudian harus cocok dengan URI route
     * `machines.show` yang sebenarnya dan parameternya hanya boleh
     * berisi segmen aman (tanpa dot-segmen, pemisah ter-encoded, atau
     * traversal). URL yang lolos dibangun ulang dari route(), sehingga
     * tidak ada URL mentah dari session yang diteruskan apa adanya.
     *
     * @param  mixed  $redirectTo
     */
    protected function validatedMachineUrl($redirectTo, Request $request): ?string
    {
        if (! is_string($redirectTo) || $redirectTo === '') {
            return null;
        }

        $parts = parse_url($redirectTo);

        if ($parts === false
            || ! isset($parts['scheme'], $parts['host'], $parts['path'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        if ($parts['scheme'] !== $request->getScheme()
            || strcasecmp($parts['host'], $request->getHost()) !== 0) {
            return null;
        }

        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);

        if ($port !== (int) $request->getPort()) {
            return null;
        }

        $path = $parts['path'];

        // Path traversal dan pemisah ter-encoded ditolak sebelum dicocokkan.
        $decodedPath = rawurldecode($path);

        if ($decodedPath !== $path
            || str_contains($path, '..')
            || str_contains($path, '\\')) {
            return null;
        }

        $route = app('router')->getRoutes()->getByName('machines.show');

        if ($route === null) {
            return null;
        }

        // URL tujuan QR yang sah selalu dibuat dengan
        // route('machines.show', $machine) di QrRedirectController, jadi
        // path harus cocok dengan URI route tersebut: prefix sebelum
        // {machine}, satu segmen parameter, lalu suffix sesudahnya.
        // Parameter yang diekstrak divalidasi sebagai satu segmen aman.
        $uri = $route->uri();
        $openBrace = strpos($uri, '{');
        $closeBrace = strpos($uri, '}');

        if ($openBrace === false || $closeBrace === false || $closeBrace < $openBrace) {
            return null;
        }

        $prefix = '/'.ltrim(substr($uri, 0, $openBrace), '/');
        $suffix = substr($uri, $closeBrace + 1);

        if (! str_starts_with($path, $prefix) || ! str_ends_with($path, $suffix)) {
            return null;
        }

        $machine = substr($path, strlen($prefix), strlen($path) - strlen($prefix) - strlen($suffix));

        if ($machine === false
            || $machine === ''
            || str_contains($machine, '/')
            || str_contains($machine, '\\')
            || str_contains($machine, '..')) {
            return null;
        }

        return route('machines.show', $machine);
    }
}
