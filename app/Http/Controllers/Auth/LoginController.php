<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Menampilkan halaman login PRIME.
 *
 * Penyerahan credential, throttle, validasi akun aktif, dan efek login
 * sepenuhnya berada di pipeline Fortify: halaman memakai native form POST
 * ke endpoint existing sehingga redirect sukses Fortify (Dashboard,
 * Machine Access, tujuan QR tervalidasi, atau ganti password wajib)
 * dan redirect gagal beserta validation error tetap mengikuti kontrak
 * existing tanpa perlu handler POST tambahan di controller ini.
 */
class LoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }
}
