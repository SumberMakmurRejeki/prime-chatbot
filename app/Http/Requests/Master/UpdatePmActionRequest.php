<?php

namespace App\Http\Requests\Master;

class UpdatePmActionRequest extends StorePmActionRequest
{
    /**
     * Update mempertahankan klasifikasi Legacy dan semantic global existing
     * selama transisi, tetapi Action baru tidak memperoleh identity global.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'action_label' => ['required', 'string', 'max:50'],
            'category' => ['sometimes', 'required', 'string', 'in:legacy_unclassified,condition,maintenance'],
            'semantic_code' => ['prohibited'],
        ];
    }
}
