<?php

namespace App\Http\Requests\PM;

use Illuminate\Foundation\Http\FormRequest;

class ApprovePmExecutionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->exists('review_note')) {
            return;
        }

        $rawReviewNote = $this->input('review_note');
        $this->merge([
            // Null eksplisit berarti kosong; field yang absen tetap tidak
            // dikirim. Nilai non-string lainnya ditolak oleh rule string.
            'review_note' => is_string($rawReviewNote) ? trim($rawReviewNote) : ($rawReviewNote ?? ''),
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'expected_revision' => ['required', 'integer', 'min:0'],
            'review_note' => ['nullable', 'string', 'max:2000'],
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
}
