<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class PmAction extends Model
{
    use HasFactory;

    public const CATEGORY_LEGACY = 'legacy_unclassified';

    public const CATEGORY_CONDITION = 'condition';

    public const CATEGORY_MAINTENANCE = 'maintenance';

    public const CONDITION_CODES = ['ok', 'ng'];

    protected $fillable = [
        'action_label',
        'category',
        'semantic_code',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Inverse subset action standard. Pivot position menentukan urutan tampil di
     * wizard dan urutan snapshot; relasi ini diurutkan agar konsisten dengan
     * PmChecksheetStandard::actions().
     */
    public function standards(): BelongsToMany
    {
        return $this->belongsToMany(PmChecksheetStandard::class, 'pm_checksheet_standard_actions', 'pm_action_id', 'pm_checksheet_standard_id')
            ->withPivot(['position', 'semantic_code'])
            ->orderByPivot('position');
    }

    public function presets(): BelongsToMany
    {
        return $this->belongsToMany(PmActionPreset::class, 'pm_action_preset_actions')
            ->withPivot(['category', 'position', 'semantic_code']);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function scopeInactive(Builder $query): void
    {
        $query->where('is_active', false);
    }
}
