<?php

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class StorePmActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Action baru dibuat Admin dengan kategori Condition atau Maintenance dan
     * tanpa semantic global; penilaian kontekstual disimpan pada pivot Preset.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'action_label' => ['required', 'string', 'max:50'],
            'category' => ['required', 'string', 'in:condition,maintenance'],
            'semantic_code' => ['prohibited'],
        ];
    }
}
