<?php

namespace App\Http\Requests\Settings;

use App\Models\User;
use App\Services\Auth\ActivityLogPresenter;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi filter Riwayat Aktivitas (TASK-19.03).
 *
 * Kontrak filter dibekukan: period today/custom, actor khusus
 * (deleted/guest/system) atau ID user existing, modul dari definisi backend,
 * outcome dari daftar tetap, dan pencarian terbatas. Nilai di luar kontrak
 * ditolak dengan pesan Indonesia.
 */
class ActivityLogIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $moduleCodes = array_column(ActivityLogPresenter::moduleOptions(), 'value');

        return [
            'period' => ['nullable', 'in:today,custom'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'user_id' => [
                'nullable',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    if (in_array($value, ['deleted', 'guest', 'system'], true)) {
                        return;
                    }

                    if (! is_string($value) || preg_match('/^\d+\z/', $value) !== 1) {
                        $fail('Pengguna tidak valid.');

                        return;
                    }

                    if (! User::query()->whereKey((int) $value)->exists()) {
                        $fail('Pengguna tidak ditemukan.');
                    }
                },
            ],
            'module' => ['nullable', 'in:,'.implode(',', $moduleCodes)],
            'outcome' => ['nullable', 'in:,success,failed,denied,unknown'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * Custom period wajib memiliki rentang tanggal yang lengkap.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('period', 'today') === 'custom') {
                $from = $this->input('date_from');
                $to = $this->input('date_to');
                if (! is_string($from) || trim($from) === '' || ! is_string($to) || trim($to) === '') {
                    $validator->errors()->add(
                        'date_from',
                        'Rentang tanggal wajib diisi untuk periode khusus.'
                    );
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'period.in' => 'Periode tidak valid.',
            'date_from.date_format' => 'Tanggal mulai tidak valid.',
            'date_to.date_format' => 'Tanggal akhir tidak valid.',
            'date_to.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal mulai.',
            'module.in' => 'Modul tidak valid.',
            'outcome.in' => 'Hasil tidak valid.',
            'search.max' => 'Pencarian terlalu panjang.',
        ];
    }

    /**
     * Filter dinormalisasi persis sesuai kontrak frontend.
     *
     * @return array{period: string, date_from: string, date_to: string, user_id: string, module: string, outcome: string, search: string}
     */
    public function normalizedFilters(): array
    {
        $period = $this->input('period', 'today');
        if (! in_array($period, ['today', 'custom'], true)) {
            $period = 'today';
        }

        $dateFrom = (string) $this->input('date_from', '');
        $dateTo = (string) $this->input('date_to', '');

        if ($period === 'today') {
            // "Hari ini" mengikuti kalender bisnis Asia/Jakarta yang sama
            // dengan batas periode controller, bukan timezone aplikasi.
            $today = now(ActivityLogPresenter::ACTIVITY_TIME_ZONE)->toDateString();
            $dateFrom = $today;
            $dateTo = $today;
        }

        return [
            'period' => $period,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'user_id' => (string) $this->input('user_id', ''),
            'module' => (string) $this->input('module', ''),
            'outcome' => (string) $this->input('outcome', ''),
            'search' => trim((string) $this->input('search', '')),
        ];
    }
}
