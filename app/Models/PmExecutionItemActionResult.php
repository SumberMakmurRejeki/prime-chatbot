<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PmExecutionItemActionResult extends Model
{
    protected $fillable = [
        'pm_execution_item_id',
        'selected_label_snapshot',
        'option_position_snapshot',
        'selected_label_identity_hash',
        // Identitas Action contextual beku; NULL untuk hasil legacy multiple.
        'action_id_snapshot',
        'action_category_snapshot',
        'condition_semantic_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'action_id_snapshot' => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PmExecutionItem::class, 'pm_execution_item_id');
    }
}
