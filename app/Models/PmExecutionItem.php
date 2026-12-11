<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PmExecutionItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'pm_execution_id',
        'pm_execution_part_id',
        'pm_checksheet_part_id',
        'pm_checksheet_standard_id',
        'part_name_snapshot',
        'standard_name_snapshot',
        'input_type_snapshot',
        'selection_mode_snapshot',
        'action_options_snapshot',
        'target_value_snapshot',
        'min_value_snapshot',
        'max_value_snapshot',
        'unit_snapshot',
        'is_required_snapshot',
        'action_value',
        'number_value',
        'is_warning',
        'warning_message',
        'note',
        // Snapshot contextual V2; NULL berarti baris legacy.
        'definition_context_snapshot',
        'maintenance_state',
        'standard_note',
    ];

    protected function casts(): array
    {
        return [
            'action_options_snapshot' => 'array',
            'target_value_snapshot' => 'decimal:2',
            'min_value_snapshot' => 'decimal:2',
            'max_value_snapshot' => 'decimal:2',
            'number_value' => 'decimal:2',
            'is_required_snapshot' => 'boolean',
            'is_warning' => 'boolean',
            'definition_context_snapshot' => 'array',
            'maintenance_state' => 'string',
        ];
    }

    /**
     * True hanya untuk item yang dibekukan oleh PM Executor V2 contextual.
     *
     * Marker version memisahkan representasi legacy dari V2 tanpa menebak
     * semantik histori lama.
     */
    public function isFrozenContextual(): bool
    {
        return $this->definition_context_snapshot !== null
            && ($this->definition_context_snapshot['version'] ?? null) === 'v2'
            && $this->selection_mode_snapshot === 'contextual';
    }

    /**
     * True untuk setiap item yang dibekukan oleh PM Executor V2, termasuk
     * Standard Action, number dan range non-contextual.
     */
    public function hasV2Definition(): bool
    {
        return $this->definition_context_snapshot !== null
            && ($this->definition_context_snapshot['version'] ?? null) === 'v2';
    }

    /**
     * Subset Action beku sesuai kategori, terurut position dari pivot Standard.
     *
     * @return array<int, array{action_id:?int,label:string,category:string,semantic_code:?string,position:int}>
     */
    public function frozenActions(string $category): array
    {
        $actions = $this->definition_context_snapshot['actions'] ?? [];

        if (! is_array($actions)) {
            return [];
        }

        return array_values(array_filter(
            $actions,
            static fn (array $action): bool => ($action['category'] ?? null) === $category,
        ));
    }

    /**
     * Snapshot lama tanpa mode tetap berperilaku sebagai Action single.
     */
    public function effectiveSelectionMode(): ?string
    {
        return $this->input_type_snapshot === 'action' ? ($this->selection_mode_snapshot ?? 'single') : null;
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(PmExecution::class, 'pm_execution_id');
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(PmChecksheetPart::class, 'pm_checksheet_part_id');
    }

    public function executionPart(): BelongsTo
    {
        return $this->belongsTo(PmExecutionPart::class, 'pm_execution_part_id');
    }

    public function standard(): BelongsTo
    {
        return $this->belongsTo(PmChecksheetStandard::class, 'pm_checksheet_standard_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(PmExecutionMedia::class);
    }

    /**
     * Hasil multiple terurut berasal dari snapshot eksekusi, bukan Action master saat ini.
     */
    public function actionResults(): HasMany
    {
        return $this->hasMany(PmExecutionItemActionResult::class, 'pm_execution_item_id')
            ->orderBy('option_position_snapshot');
    }

    public function scopeByStatus(Builder $query, bool $isWarning): void
    {
        $query->where('is_warning', $isWarning);
    }
}
