<?php

namespace App\Http\Requests\PM;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UploadPmMediaRequest extends FormRequest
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
        $this->merge([
            'part_note' => trim((string) $this->input('part_note')),
        ]);
    }

    /**
     * @return array<string, array<int, ValidationRule|string>|string>
     */
    public function rules(): array
    {
        return [
            'execution_id' => ['nullable', 'integer', 'min:1'],
            'execution_item_id' => ['nullable', 'integer', 'min:1'],
            'execution_part_id' => ['nullable', 'integer', 'min:1'],
            'part_id' => ['nullable', 'integer'],
            'part_note' => ['nullable', 'string'],
            'media_file' => ['required', 'file'],
        ];
    }
}
