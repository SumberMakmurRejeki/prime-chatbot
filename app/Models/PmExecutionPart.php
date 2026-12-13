<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Part beku milik satu execution pada kontrak part_v1.
 *
 * Identitas master hanya direkam sebagai snapshot integer tanpa foreign key,
 * sehingga histori execution tetap utuh meski Master Part berubah/dihapus.
 */
class PmExecutionPart extends Model
{
    protected $fillable = [
        'part_id_snapshot',
        'part_name_snapshot',
        'position',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'part_id_snapshot' => 'integer',
            'position' => 'integer',
        ];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(PmExecution::class, 'pm_execution_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PmExecutionItem::class, 'pm_execution_part_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(PmExecutionMedia::class, 'pm_execution_part_id');
    }
}
