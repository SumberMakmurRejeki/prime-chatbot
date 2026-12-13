<?php

// Konfigurasi Fortify Assignment A hanya mengaktifkan pipeline login akun
// dengan guard web dan field username existing.

return [

    /*
    |--------------------------------------------------------------------------
    | Guard dan field login
    |--------------------------------------------------------------------------
    |
    | Assignment A memakai guard `web`, model User existing, dan field
    | `username`. Pemetaan nama field tidak mengubah kontrak form existing:
    | Blade tetap mengirim `username` dan `password`.
    |
    */

    'guard' => 'web',

    'middleware' => ['web'],

    'auth_middleware' => 'auth',

    'passwords' => 'users',

    'username' => 'username',

    'email' => 'username',

    /*
    |--------------------------------------------------------------------------
    | Views dan redirect bawaan Fortify
    |--------------------------------------------------------------------------
    |
    | Views dinonaktifkan karena Login UI, route GET /login, dan route
    | POST /logout existing dipertahankan. Fortify hanya memiliki pipeline
    | POST /login; route aplikasi tidak boleh terduplikasi oleh Fortify.
    |
    */

    'views' => false,

    'home' => '/dashboard',

    'prefix' => '',

    'domain' => null,

    /*
    |--------------------------------------------------------------------------
    | Normalisasi username dan rate limiting
    |--------------------------------------------------------------------------
    |
    | Username tetap case-sensitive sesuai perilaku existing. Limiter login
    | bernama dinonaktifkan agar satu-satunya mekanisme adalah pipeline
    | native Fortify (5 percobaan per 60 detik per akun/IP).
    |
    */

    'lowercase_usernames' => false,

    'limiters' => [
        'login' => null,
        'passkeys' => null,
    ],

    'paths' => [
        'login' => null,
        'logout' => null,
        'password' => [
            'request' => null,
            'reset' => null,
            'email' => null,
            'update' => null,
            'confirm' => null,
            'confirmation' => null,
        ],
        'register' => null,
        'verification' => [
            'notice' => null,
            'verify' => null,
            'send' => null,
        ],
        'user-profile-information' => [
            'update' => null,
        ],
        'user-password' => [
            'update' => null,
        ],
        'two-factor' => [
            'login' => null,
            'enable' => null,
            'confirm' => null,
            'disable' => null,
            'qr-code' => null,
            'secret-key' => null,
            'recovery-codes' => null,
        ],
        'passkey' => [
            'login-options' => null,
            'login' => null,
            'confirm-options' => null,
            'confirm' => null,
            'registration-options' => null,
            'store' => null,
            'destroy' => null,
        ],
    ],

    'redirects' => [
        'login' => null,
        'logout' => null,
        'password-confirmation' => null,
        'register' => null,
        'email-verification' => null,
        'password-reset' => null,
    ],

    'passkeys' => [
        'relying_party_id' => parse_url(config('app.url'), PHP_URL_HOST),
        'allowed_origins' => [config('app.url')],
        'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', config('app.key')),
        'timeout' => 60000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Fitur yang diaktifkan Assignment A
    |--------------------------------------------------------------------------
    |
    | Semua fitur akun di luar login akun dinonaktifkan: tidak ada public
    | registration, password reset, email verification, update profil atau
    | password, two-factor authentication, maupun passkeys.
    |
    */

    'features' => [
        // Assignment A hanya memakai pipeline login akun; tidak ada fitur
        // tambahan yang diaktifkan pada tahap ini.
    ],

];
