<?php

namespace App\Http\Requests\Auth;

use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;

/**
 * Request login akun PRIME untuk pipeline Fortify.
 *
 * Kelas ini mewarisi request Fortify agar type-hint pada
 * AuthenticatedSessionController menerima request aplikasi, sambil
 * mempertahankan trim username, batas panjang, dan pesan Bahasa
 * Indonesia dari kontrak existing.
 */
class LoginRequest extends FortifyLoginRequest
{
    protected $redirectRoute = 'login';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        // Remember-me dinonaktifkan server-side: nilai apa pun dari form
        // atau JSON selalu dipaksa false agar tidak ada persistent
        // authentication di luar kontrak idle/absolute timeout.
        $this->merge([
            'username' => trim((string) $this->input('username')),
            'remember' => false,
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Pesan validasi login akun memakai Bahasa Indonesia agar konsisten dengan
     * bahasa antarmuka login. Aturan validasi dan pemetaan field tetap sama.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'username.required' => 'Username wajib diisi.',
            'password.required' => 'Kata sandi wajib diisi.',
        ];
    }
}
