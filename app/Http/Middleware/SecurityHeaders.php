<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Tambahkan header keamanan dasar tanpa mengubah isi respons.
     *
     * CSP dipasang sebagai Report-Only: pelanggaran hanya dilaporkan,
     * tidak pernah memblokir Vite/Inertia, Vuetify, kamera, atau media,
     * dan tidak memakai unsafe-inline/unsafe-eval untuk script. Kebijakan
     * penegakan penuh memerlukan keputusan tersendiri setelah laporan
     * pelanggaran dievaluasi (NOT VERIFIED). HSTS hanya dipasang pada
     * request HTTPS production yang host-nya cocok persis dengan host
     * APP_URL ber-skema https; pencocokan ini bukan validasi kepemilikan
     * DNS. Kamera hanya diizinkan untuk origin sendiri melalui
     * Permissions-Policy.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'accelerometer=(), camera=(self), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), payment=(), usb=()',
            // Report-only tidak memblokir apa pun; style-src unsafe-inline
            // hanya untuk atribut style Vuetify/Blade yang sudah terbukti,
            // bukan untuk script.
            'Content-Security-Policy-Report-Only' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; font-src 'self' data:; connect-src 'self' ws: wss:; worker-src 'self' blob:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'",
        ];

        if ($this->isProductionHttpsRequest($request)) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        foreach ($headers as $name => $value) {
            // Header downstream yang sudah ditetapkan selalu dipertahankan.
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /**
     * HSTS hanya berlaku bila request HTTPS production berada pada host
     * yang sama persis dengan host APP_URL production ber-skema https.
     * Host tak terkait, APP_URL http, domain development .test/.local,
     * localhost, dan alamat IP tidak pernah menerima HSTS. Kecocokan host
     * konfigurasi ini tidak membuktikan kepemilikan DNS.
     */
    protected function isProductionHttpsRequest(Request $request): bool
    {
        if (! $request->isSecure() || ! app()->isProduction()) {
            return false;
        }

        $appUrl = (string) config('app.url', '');

        if (! str_starts_with(strtolower($appUrl), 'https://')) {
            return false;
        }

        $configuredHost = strtolower((string) parse_url($appUrl, PHP_URL_HOST));

        if ($configuredHost === '') {
            return false;
        }

        $host = strtolower((string) $request->getHost());

        if ($host !== $configuredHost) {
            return false;
        }

        if ($host === '' || $host === 'localhost' || ! str_contains($host, '.')) {
            return false;
        }

        if (str_ends_with($host, '.test') || str_ends_with($host, '.local') || str_ends_with($host, '.invalid')) {
            return false;
        }

        return filter_var($host, FILTER_VALIDATE_IP) === false;
    }
}
