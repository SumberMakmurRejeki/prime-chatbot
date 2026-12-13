<?php

namespace App\Http\Requests\PM;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Identitas occurrence untuk Start V2.
 *
 * Field opsional agar kontrak Start legacy tetap berlaku; ketiadaannya
 * mempertahankan jalur legacy beserta guard contextual-nya.
 */
class StartPmExecutionRequest extends FormRequest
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
        return [
            'expected_occurrence_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'expected_occurrence_id.integer' => 'Identitas occurrence PM tidak valid.',
            'expected_occurrence_id.min' => 'Identitas occurrence PM tidak valid.',
        ];
    }
}
