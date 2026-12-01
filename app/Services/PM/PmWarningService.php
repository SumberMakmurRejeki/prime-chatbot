<?php

namespace App\Services\PM;

use Illuminate\Validation\ValidationException;

class PmWarningService
{
    /** Batas kolom DECIMAL(12,2) yang dipakai snapshot dan hasil execution. */
    private const DECIMAL_INTEGER_DIGITS = 10;

    private const DECIMAL_SCALE = 2;

    /**
     * Menormalkan nilai ukur ke presisi kolom DECIMAL(12,2).
     *
     * Nilai yang memerlukan pembulatan, scientific notation, atau melebihi
     * kapasitas kolom ditolak agar assessment tidak berubah diam-diam. Nilai
     * kosong tetap NULL sehingga Draft parsial dapat disimpan.
     *
     * @throws ValidationException
     */
    public function normalizeMeasuredValue(mixed $raw, string $field): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_float($raw)) {
            // Nilai float non-finite tidak dapat disimpan ke DECIMAL(12,2)
            // sehingga diperlakukan sebagai validation error, bukan HTTP 500.
            if (! is_finite($raw)) {
                throw ValidationException::withMessages([$field => 'Hasil harus berupa angka desimal yang valid.']);
            }

            // json_encode mempertahankan digit aktual float; nilai biner yang
            // tidak dapat dipastikan akan ditolak oleh pola desimal di bawah.
            $raw = json_encode($raw, JSON_THROW_ON_ERROR);
        } elseif (is_int($raw)) {
            $raw = (string) $raw;
        }

        if (! is_string($raw)) {
            throw ValidationException::withMessages([$field => 'Hasil harus berupa angka.']);
        }

        $value = trim($raw);

        if ($value === '') {
            return null;
        }

        // Scientific notation, NaN, Infinity, pemisah ribuan, dan campuran
        // koma-titik bukan angka DECIMAL(12,2) yang deterministik.
        if (preg_match('/^[+-]?\d{1,10}(?:[.,]\d{1,2})?$/', $value) !== 1) {
            throw ValidationException::withMessages([
                $field => 'Hasil harus berupa angka desimal dengan maksimal dua digit di belakang koma.',
            ]);
        }

        // Setelah pola lolos hanya ada satu jenis pemisah sehingga koma dapat
        // dipetakan ke titik tanpa menebak pemisah ribuan.
        $value = str_replace(',', '.', $value);
        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '+-');
        [$integer, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;

        if (strlen($integer) > self::DECIMAL_INTEGER_DIGITS) {
            throw ValidationException::withMessages([$field => 'Nilai angka melebihi kapasitas penyimpanan.']);
        }

        // Scale selalu diisi tepat dua digit agar nilai yang disimpan sesuai
        // kolom DECIMAL(12,2) tanpa pembulatan diam-diam.
        $fraction = str_pad(substr($fraction, 0, self::DECIMAL_SCALE), self::DECIMAL_SCALE, '0');
        $normalized = $integer.'.'.$fraction;

        return $negative && $normalized !== '0.00' ? '-'.$normalized : $normalized;
    }

    /**
     * Menentukan warning dari semantic Condition yang sudah dibekukan.
     *
     * Hanya semantic 'ng' yang menghasilkan warning. 'ok' dan semantic yang
     * belum dijawab (null) tidak boleh dianggap NG, dan label Action tidak
     * pernah dipakai sebagai pengganti semantic.
     *
     * @return array{is_warning:bool,warning_message:?string}
     */
    public function evaluateCondition(?string $semantic): array
    {
        $normalized = strtolower(trim((string) $semantic));

        if ($normalized === 'ng') {
            return [
                'is_warning' => true,
                'warning_message' => 'Kondisi mesin terdeteksi NG dan memerlukan tindak lanjut.',
            ];
        }

        // 'ok', null, dan semantic historis yang tidak dikenal tidak
        // menghasilkan warning palsu.
        return [
            'is_warning' => false,
            'warning_message' => null,
        ];
    }

    /**
     * @param  array{input_type:string,target_value:float|int|string|null,min_value:float|int|string|null,max_value:float|int|string|null,unit:string|null}  $standardSnapshot
     * @return array{is_warning:bool,warning_message:?string}
     */
    public function evaluate(array $standardSnapshot, float|int|string|null $numericValue): array
    {
        $inputType = (string) ($standardSnapshot['input_type'] ?? '');
        $unit = (string) ($standardSnapshot['unit'] ?? '');

        if ($inputType === 'action' || $numericValue === null || $numericValue === '') {
            return [
                'is_warning' => false,
                'warning_message' => null,
            ];
        }

        $value = (float) $numericValue;

        if ($inputType === 'number') {
            $target = $standardSnapshot['target_value'];

            if ($target === null || $target === '') {
                return [
                    'is_warning' => false,
                    'warning_message' => null,
                ];
            }

            $targetNumber = (float) $target;

            if ($value !== $targetNumber) {
                return [
                    'is_warning' => true,
                    'warning_message' => sprintf(
                        'Nilai %.2f %s tidak sesuai target %.2f %s.',
                        $value,
                        $unit,
                        $targetNumber,
                        $unit,
                    ),
                ];
            }

            return [
                'is_warning' => false,
                'warning_message' => null,
            ];
        }

        if ($inputType === 'range') {
            $min = $standardSnapshot['min_value'];
            $max = $standardSnapshot['max_value'];

            if ($min === null || $max === null || $min === '' || $max === '') {
                return [
                    'is_warning' => false,
                    'warning_message' => null,
                ];
            }

            $minNumber = (float) $min;
            $maxNumber = (float) $max;

            if ($value < $minNumber || $value > $maxNumber) {
                return [
                    'is_warning' => true,
                    'warning_message' => sprintf(
                        'Nilai %.2f %s di luar range %.2f - %.2f %s.',
                        $value,
                        $unit,
                        $minNumber,
                        $maxNumber,
                        $unit,
                    ),
                ];
            }
        }

        return [
            'is_warning' => false,
            'warning_message' => null,
        ];
    }
}
