<?php

namespace App\Http\Requests\PM;

use App\Services\PM\PmWarningService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class UpdatePmReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->exists('items')) {
            $rawItems = $this->input('items');
            if (is_array($rawItems)) {
                $items = [];
                foreach ($rawItems as $itemId => $itemPayload) {
                    if (! is_array($itemPayload)) {
                        // Bentuk salah tetap diteruskan agar rule items.*
                        // menolaknya, bukan diabaikan oleh normalisasi.
                        $items[$itemId] = $itemPayload;

                        continue;
                    }

                    $normalized = [];
                    foreach ($itemPayload as $key => $value) {
                        if ($key === 'action_value' && is_array($value)) {
                            // Multiple Action dikirim sebagai daftar pilihan;
                            // jangan dipaksa menjadi string tunggal.
                            $normalized[$key] = array_values(array_map(
                                static fn (mixed $choice): mixed => is_string($choice) ? strtoupper(trim($choice)) : $choice,
                                $value,
                            ));
                        } elseif ($key === 'action_value' && is_string($value)) {
                            $normalized[$key] = strtoupper(trim($value));
                        } else {
                            // Nilai null/array/non-string dibiarkan agar rule
                            // tipe yang menolak, bukan cast yang memicu 500.
                            $normalized[$key] = $value;
                        }
                    }
                    $items[$itemId] = $normalized;
                }
                $merged['items'] = $items;
            } else {
                $merged['items'] = $rawItems;
            }
        }

        if ($this->exists('part_notes')) {
            $rawPartNotes = $this->input('part_notes');
            if (is_array($rawPartNotes)) {
                $partNotes = [];
                foreach ($rawPartNotes as $partId => $value) {
                    $partNotes[$partId] = is_string($value) ? trim($value) : $value;
                }
                $merged['part_notes'] = $partNotes;
            } else {
                $merged['part_notes'] = $rawPartNotes;
            }
        }

        if ($this->exists('change_note')) {
            $rawChangeNote = $this->input('change_note');
            $merged['change_note'] = is_string($rawChangeNote) ? trim($rawChangeNote) : $rawChangeNote;
        }

        // submitted_at dan review_note tidak diisi null saat absen: service
        // membedakan field absen (tidak berubah) dari field eksplisit blank.
        if ($this->exists('submitted_at')) {
            $rawSubmittedAt = $this->input('submitted_at');
            if (is_string($rawSubmittedAt)) {
                $trimmed = trim($rawSubmittedAt);
                $merged['submitted_at'] = $trimmed !== '' ? str_replace('T', ' ', $trimmed) : $trimmed;
            } else {
                $merged['submitted_at'] = $rawSubmittedAt;
            }
        }
        if ($this->exists('review_note')) {
            $rawReviewNote = $this->input('review_note');
            $merged['review_note'] = is_string($rawReviewNote) ? trim($rawReviewNote) : $rawReviewNote;
        }

        $this->merge($merged);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'expected_revision' => ['required', 'integer', 'min:0'],
            'execution_contextual' => ['nullable', 'array'],
            'execution_contextual.*' => [
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }
                    if (array_diff(array_keys($value), ['condition_action_id', 'maintenance']) !== []) {
                        $fail('Payload contextual mengandung field yang tidak diizinkan.');
                    }
                },
            ],
            'execution_contextual.*.condition_action_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'execution_contextual.*.maintenance' => [
                'sometimes',
                'nullable',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }
                    if (array_diff(array_keys($value), ['state', 'action_ids']) !== []) {
                        $fail('Payload Maintenance mengandung field yang tidak diizinkan.');
                    }
                },
            ],
            'execution_contextual.*.maintenance.state' => ['sometimes', 'nullable', 'in:none,performed'],
            'execution_contextual.*.maintenance.action_ids' => ['sometimes', 'array'],
            'execution_clear' => ['nullable', 'array'],
            'execution_clear.*' => ['in:1'],
            'items' => ['nullable', 'array'],
            'items.*' => [
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }
                    if (array_diff(array_keys($value), ['action_value', 'number_value']) !== []) {
                        $fail('Payload item mengandung field yang tidak diizinkan.');
                    }
                },
            ],
            'items.*.action_value' => [
                'nullable',
                // Array = hasil Action multiple; scalar tetap divalidasi seperti Action single.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_array($value)) {
                        foreach ($value as $choice) {
                            if (! is_string($choice) || trim($choice) === '' || mb_strlen($choice, 'UTF-8') > 50) {
                                $fail('Pilihan Action multiple tidak valid.');

                                return;
                            }
                        }

                        return;
                    }
                    if (! is_string($value) || mb_strlen($value, 'UTF-8') > 50) {
                        $fail('Nilai action tidak valid.');
                    }
                },
            ],
            'items.*.number_value' => [
                'nullable',
                // Sintaks desimal tunggal mengikuti normalizer bersama agar
                // validasi HTTP dan service tidak menyimpang.
                function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        app(PmWarningService::class)->normalizeMeasuredValue($value, $attribute);
                    } catch (ValidationException $exception) {
                        $fail(collect($exception->errors())->flatten()->first()
                            ?? 'Hasil harus berupa angka desimal dengan maksimal dua digit di belakang koma.');
                    }
                },
            ],
            'standard_notes' => ['nullable', 'array'],
            'standard_notes.*' => ['nullable', 'string'],
            'part_notes' => ['nullable', 'array'],
            'part_notes.*' => ['nullable', 'string'],
            'submitted_at' => ['sometimes', 'required', 'date'],
            'change_note' => ['required', 'string', 'max:1000'],
            'review_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'expected_revision.required' => 'Versi data PM tidak tersedia. Silakan muat ulang data terbaru sebelum menyimpan.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'submitted_at' => 'tanggal submit PM',
        ];
    }
}
