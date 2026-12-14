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
     * CSP dan HSTS sengaja tidak dipasang pada tahap ini (NOT VERIFIED):
     * kebijakan CSP yang aman untuk Vite dev pada request HTTPS serta
     * persistensi HSTS pada domain .test masih memerlukan keputusan
     * tersendiri. Kamera hanya diizinkan untuk origin sendiri melalui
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
        ];

        foreach ($headers as $name => $value) {
            // Header downstream yang sudah ditetapkan selalu dipertahankan.
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
