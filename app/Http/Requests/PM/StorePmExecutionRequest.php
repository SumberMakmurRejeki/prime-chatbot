<?php

namespace App\Http\Requests\PM;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePmExecutionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Bentuk Action harus tetap utuh agar array multiple dan key yang absen tidak menjadi scalar/CLEAR.
        // Nilai catatan invalid juga dibiarkan utuh agar validator yang menolaknya.
        if ($this->exists('part_notes')) {
            $raw = $this->input('part_notes');

            if (is_array($raw)) {
                $this->merge([
                    'part_notes' => array_map(
                        static fn ($value) => is_string($value) ? trim($value) : $value,
                        $raw,
                    ),
                ]);
            }
        }
    }

    /**
     * @return array<string, array<int, ValidationRule|string>|string>
     */
    public function rules(): array
    {
        return [
            'execution_id' => ['nullable', 'integer', 'min:1'],
            'execution_contextual' => ['nullable', 'array'],
            'execution_contextual.*' => ['array:condition_action_id,maintenance'],
            'execution_contextual.*.condition_action_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'execution_contextual.*.maintenance' => ['sometimes', 'nullable', 'array:state,action_ids'],
            'execution_contextual.*.maintenance.state' => ['sometimes', 'nullable', 'in:performed,none'],
            'execution_contextual.*.maintenance.action_ids' => ['sometimes', 'array'],
            'execution_contextual.*.maintenance.action_ids.*' => ['integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'execution_action' => ['nullable', 'array'],
            'execution_action.*' => ['nullable'],
            'execution_clear' => ['nullable', 'array'],
            'execution_clear.*' => ['in:1'],
            'execution_number' => ['nullable', 'array'],
            'execution_number.*' => ['nullable'],
            'part_notes' => ['nullable', 'array'],
            'part_notes.*' => ['nullable', 'string'],
            'standard_notes' => ['nullable', 'array'],
            'standard_notes.*' => ['nullable', 'string'],
            // Konfirmasi eksplisit untuk konversi Maintenance kosong menjadi
            // "tidak ada tindakan" pada Submit Mixed V2.
            'confirm_maintenance_none' => ['sometimes', 'boolean'],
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
