<?php

namespace App\Http\Requests\Master;

use App\Models\PmActionPreset;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePmActionPresetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'preset_name' => ['required', 'string', 'max:100', 'unique:pm_action_presets,preset_name,'.((int) ($this->route('preset') instanceof PmActionPreset ? $this->route('preset')->getKey() : $this->route('preset')))],
            'description' => ['nullable', 'string', 'max:2000'],
            'actions' => ['required', 'array', 'min:1', 'max:100'],
            'actions.*.id' => ['required', 'integer', 'distinct', 'exists:pm_actions,id'],
            'actions.*.semantic_code' => ['present', 'nullable', 'in:ok,ng'],
        ];
    }
}
