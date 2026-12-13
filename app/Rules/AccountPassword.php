<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Menolak password yang mudah ditebak tanpa mewajibkan kombinasi karakter.
 *
 * Aturan ini hanya memeriksa dua kondisi bisnis: password tidak boleh sama
 * dengan username (perbandingan case-insensitive) dan tidak boleh termasuk
 * daftar password umum yang dipelihara secara offline. Panjang minimum
 * delapan karakter tetap ditegakkan oleh `Password::min(8)` pada pemanggil.
 *
 * Password tidak pernah di-trim, di-lowercase, atau dinormalisasi sebelum
 * hashing maupun authentication. Lowercase hanya dipakai untuk perbandingan
 * pada validasi ini.
 */
class AccountPassword implements ValidationRule
{
    /**
     * Daftar password umum yang ditolak.
     *
     * Daftar disimpan lowercase dan diperiksa secara offline agar validasi
     * tidak bergantung pada external API. Entri baru wajib dinilai ulang
     * terhadap kebutuhan bisnis sebelum ditambahkan.
     *
     * @var array<int, string>
     */
    private const COMMON_PASSWORDS = [
        '1q2w3e4r',
        '1qaz2wsx',
        'abc12345',
        'abcd1234',
        'admin123',
        'adminadmin',
        'administrator',
        'android123',
        'anjing123',
        'asdf1234',
        'asdfghjk',
        'bandung123',
        'banana123',
        'baseball',
        'batman123',
        'bismillah',
        'bismillah123',
        'buster123',
        'changeme',
        'changeme123',
        'charlie1',
        'cintaku123',
        'computer',
        'cookie123',
        'default123',
        'dragon123',
        'facebook',
        'football',
        'freedom1',
        'friday123',
        'george123',
        'ginger123',
        'golden123',
        'google123',
        'harley123',
        'hockey123',
        'hunter123',
        'iloveyou',
        'indonesia',
        'instagram',
        'internet',
        'iphone123',
        'jakarta123',
        'january2025',
        'jennifer',
        'jordan23',
        'killer123',
        'kucing123',
        'letmein123',
        'linkedin',
        'master123',
        'michael123',
        'minecraft',
        'monday123',
        'monkey123',
        'nabila123',
        'naruto123',
        'nothing',
        'operator123',
        'orange123',
        'p@ssw0rd',
        'p@ssword',
        'passw0rd',
        'password',
        'password1',
        'password123',
        'pepper123',
        'pokemon123',
        'prime123',
        'prime2024',
        'prime2025',
        'prime2026',
        'princess',
        'purple123',
        'qazwsxedc',
        'qwerty12',
        'qwerty123',
        'qwertyuiop',
        'rahasia',
        'rahasia123',
        'ranger123',
        'samsung123',
        'sandi123',
        'sayang123',
        'secret123',
        'shadow123',
        'silver123',
        'soccer123',
        'spring2025',
        'starwars',
        'summer2024',
        'summer2025',
        'sunshine',
        'superman',
        'surabaya123',
        'temporary',
        'temporary123',
        'trustno1',
        'twitter123',
        'welcome123',
        'whatsapp',
        'whatever',
        'winter2024',
        'winter2025',
        'zaq12wsx',
        'zxcvbnm1',
    ];

    public function __construct(
        private string $username,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Password wajib berupa teks.');

            return;
        }

        $normalizedPassword = mb_strtolower($value);

        // Perbandingan username hanya untuk validasi, bukan normalisasi
        // password atau perubahan mekanisme login username.
        if ($normalizedPassword === mb_strtolower($this->username)) {
            $fail('Password tidak boleh sama dengan username.');

            return;
        }

        if (in_array($normalizedPassword, self::COMMON_PASSWORDS, true)) {
            $fail('Password terlalu umum dan mudah ditebak.');
        }
    }
}
