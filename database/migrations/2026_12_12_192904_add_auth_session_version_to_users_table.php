<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahkan versi session autentikasi per akun.
     *
     * Kolom ini adalah penanda validitas session: setiap tindakan lifecycle
     * yang harus mencabut akses lama menaikkan versi, sehingga session lama
     * (termasuk yang berasal dari recaller cookie) kehilangan akses pada
     * protected request berikutnya. Default 0 mempertahankan akun existing;
     * login pertama setelah deployment menulis snapshot versi ke session.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('auth_session_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('auth_session_version');
        });
    }
};
