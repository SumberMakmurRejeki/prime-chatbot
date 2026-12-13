<?php

namespace App\Http\Requests\Auth;

use App\Rules\AccountPassword;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Validasi penggantian password sementara oleh pemilik akun.
 *
 * Password baru memakai policy permanen yang sama dengan jalur pembuatan
 * akun: minimal delapan karakter, menolak password umum, dan menolak nilai
 * yang sama dengan username. Pemeriksaan password saat ini terhadap record
 * tergunci dilakukan kembali di controller saat penyimpanan.
 */
class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, ValidationRule|string>|string>
     */
    public function rules(): array
    {
        $username = (string) $this->user()?->username;

        return [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => [
                'required',
                'string',
                'confirmed',
                Password::min(8),
                new AccountPassword($username),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.required' => 'Password sementara wajib diisi.',
            'current_password.current_password' => 'Password sementara tidak sesuai.',
            'password.required' => 'Password baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi password baru tidak sesuai.',
            'password.min' => 'Password baru minimal menggunakan 8 karakter.',
        ];
    }
}
