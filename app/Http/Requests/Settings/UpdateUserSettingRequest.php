<?php

namespace App\Http\Requests\Settings;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserSettingRequest extends FormRequest
{
    protected $redirectRoute = 'settings-users.index';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $userId = (int) $this->route('userId');

        $this->merge([
            'name' => trim((string) $this->input('name')),
            'username' => strtolower(trim((string) $this->input('username'))),
            'role' => strtolower(trim((string) $this->input('role'))),
            'is_active' => filter_var($this->input('is_active', '1'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
            'modal_action' => 'edit',
            'user_id' => $userId,
        ]);
    }

    /**
     * @return array<string, array<int, ValidationRule|string>|string>
     */
    public function rules(): array
    {
        $userId = (int) $this->route('userId');

        return [
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:50', Rule::unique('users', 'username')->ignore($userId)],
            'role' => ['required', Rule::in(['admin', 'operator'])],
            'is_active' => ['required', 'boolean'],
            'manage_ai' => ['sometimes', 'boolean'],
            'current_password' => ['sometimes', 'string'],
            'modal_action' => ['nullable', 'string'],
            'user_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * Perubahan kapabilitas AI hanya boleh diajukan oleh pemegang izin
     * manage_ai yang mengonfirmasi credential mereka seperti pada endpoint
     * grant/revoke existing. Kapabilitas yang dinilai adalah nilai efektif
     * hasil update: role operator selalu menyelesaikan kapabilitas menjadi
     * false, sehingga menurunkan Admin Pengelola AI menjadi Operator pun
     * merupakan revoke yang memerlukan izin dan password yang sama. Role
     * Admin tanpa field manage_ai mempertahankan kapabilitas efektif,
     * sehingga edit akun biasa tidak dianggap perubahan kapabilitas.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('manage_ai') || $validator->errors()->has('role')) {
                return;
            }

            $target = User::query()->find((int) $this->route('userId'));

            if (! $target) {
                return;
            }

            $incomingRole = strtolower(trim((string) $this->input('role', $target->role)));

            if (! in_array($incomingRole, ['admin', 'operator'], true)) {
                return;
            }

            $requested = $this->has('manage_ai') ? (bool) $this->input('manage_ai') : null;

            // Grant eksplisit kepada Operator selalu ditolak; kapabilitas
            // tidak pernah berlaku di luar role Admin.
            if ($requested === true && $incomingRole !== 'admin') {
                $validator->errors()->add(
                    'manage_ai',
                    'Hak akses mengelola AI hanya berlaku untuk Admin.',
                );

                return;
            }

            $effective = $target->role === 'admin' && $target->manage_ai;
            $resolved = $incomingRole === 'admin'
                ? ($requested ?? $effective)
                : false;

            if ($resolved === $effective) {
                return;
            }

            if (! $this->user()?->can('manage_ai')) {
                $validator->errors()->add(
                    'manage_ai',
                    'Hanya Pengelola AI yang dapat mengubah hak akses mengelola AI.',
                );

                return;
            }

            if (! $this->filled('current_password')) {
                $validator->errors()->add(
                    'current_password',
                    'Password saat ini wajib diisi untuk mengubah hak akses mengelola AI.',
                );

                return;
            }

            if (! app('hash')->check((string) $this->input('current_password'), (string) $this->user()->password)) {
                $validator->errors()->add(
                    'current_password',
                    'Password saat ini tidak sesuai.',
                );
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama wajib diisi.',
            'username.required' => 'Username wajib diisi.',
            'username.unique' => 'Username sudah digunakan.',
            'role.required' => 'Role wajib dipilih.',
            'role.in' => 'Role wajib Admin atau Operator.',
            'is_active.required' => 'Status wajib dipilih.',
            'manage_ai.boolean' => 'Hak akses mengelola AI harus bernilai benar atau salah.',
            'current_password.string' => 'Password saat ini harus berupa teks.',
        ];
    }
}
