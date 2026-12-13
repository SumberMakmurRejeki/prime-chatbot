<?php

namespace App\Http\Requests\Settings;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Validasi reset password oleh Admin yang melakukan tindakan.
 *
 * Admin tidak lagi menentukan password target. Sistem menerbitkan password
 * sementara melalui TemporaryPasswordIssuer setelah credential Admin
 * terkonfirmasi. Percobaan konfirmasi yang gagal dibatasi dengan
 * RateLimiter berdasarkan identitas Admin dan alamat IP.
 */
class ResetUserSettingPasswordRequest extends FormRequest
{
    protected $redirectRoute = 'settings-users.index';

    /**
     * Field credential tidak boleh masuk old input session saat validasi
     * gagal, termasuk jalur web non-JSON.
     */
    protected $dontFlash = ['current_password', 'password', 'password_confirmation', 'admin_password'];

    /**
     * Batas percobaan konfirmasi password Admin yang gagal.
     */
    private const MAX_ATTEMPTS = 5;

    /**
     * Jendela decay rate limiter dalam detik.
     */
    private const DECAY_SECONDS = 60;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'admin_password' => (string) $this->input('admin_password'),
            'modal_action' => 'reset_password',
            'user_id' => (int) $this->route('userId'),
        ]);
    }

    /**
     * @return array<string, array<int, ValidationRule|string>|string>
     */
    public function rules(): array
    {
        return [
            'admin_password' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $this->ensureAdminPasswordAttemptAllowed();

                    $actor = $this->user();

                    if (! $actor instanceof User || ! $actor->is_active || ! $this->passwordMatchesActor($actor, (string) $value)) {
                        $this->hitAdminPasswordRateLimiter();
                        $fail('Password Anda tidak sesuai.');
                    }
                },
            ],
            'modal_action' => ['nullable', 'string'],
            'user_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'admin_password.required' => 'Password Anda wajib diisi untuk melanjutkan.',
        ];
    }

    /**
     * Periksa apakah actor cocok dengan hash yang tersimpan.
     */
    private function passwordMatchesActor(User $actor, string $password): bool
    {
        return Hash::check($password, (string) $actor->password);
    }

    /**
     * Tolak percobaan bila batas gagal sudah tercapai.
     */
    private function ensureAdminPasswordAttemptAllowed(): void
    {
        if (RateLimiter::tooManyAttempts($this->rateLimitKey(), self::MAX_ATTEMPTS)) {
            abort(429, 'Terlalu banyak percobaan. Silakan coba lagi nanti.');
        }
    }

    /**
     * Catat satu percobaan konfirmasi yang gagal.
     */
    private function hitAdminPasswordRateLimiter(): void
    {
        RateLimiter::hit($this->rateLimitKey(), self::DECAY_SECONDS);
    }

    /**
     * Kunci limiter dibangun dari identitas Admin dan IP request.
     */
    private function rateLimitKey(): string
    {
        $actorId = $this->user()?->getKey() ?? 'guest';

        return 'reset-password-admin:'.$actorId.':'.($this->ip() ?? 'unknown');
    }
}
