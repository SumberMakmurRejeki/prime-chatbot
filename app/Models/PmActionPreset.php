<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class PmActionPreset extends Model
{
    use HasFactory;

    protected $fillable = ['preset_name', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function actions(): BelongsToMany
    {
        return $this->belongsToMany(PmAction::class, 'pm_action_preset_actions')
            ->withPivot(['category', 'position', 'semantic_code'])
            ->orderByPivot('position');
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
