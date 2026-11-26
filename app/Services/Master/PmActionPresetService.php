<?php

namespace App\Services\Master;

use App\Models\PmAction;
use App\Models\PmActionPreset;
use App\Services\Auth\ActivityLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PmActionPresetService
{
    public function __construct(private ActivityLogService $activityLog) {}

    /** @param array{preset_name:string,description?:?string,actions:array<int,array{id:int,category:string}>} $data */
    public function create(Request $request, array $data): PmActionPreset
    {
        return DB::transaction(function () use ($request, $data): PmActionPreset {
            $this->validateActions($data['actions']);
            $preset = PmActionPreset::query()->create([
                'preset_name' => trim($data['preset_name']),
                'description' => $data['description'] ?? null,
            ]);
            $this->syncActions($preset, $data['actions']);
            $this->log($request, 'create', $preset, null);

            return $preset;
        });
    }

    /** @param array{preset_name:string,description?:?string,actions:array<int,array{id:int,category:string}>} $data */
    public function update(Request $request, PmActionPreset $preset, array $data): PmActionPreset
    {
        return DB::transaction(function () use ($request, $preset, $data): PmActionPreset {
            $locked = PmActionPreset::query()->whereKey($preset->id)->lockForUpdate()->firstOrFail();
            $oldValues = $this->auditValues($locked);
            $this->validateActions($data['actions']);
            $locked->update([
                'preset_name' => trim($data['preset_name']),
                'description' => $data['description'] ?? null,
            ]);
            $this->syncActions($locked, $data['actions']);
            $this->log($request, 'update', $locked, $oldValues);

            return $locked;
        });
    }

    /** Memastikan preset memuat Condition OK dan NG; Maintenance boleh tidak ada. */
    private function validateActions(array $actions): void
    {
        $ids = array_column($actions, 'id');
        $found = PmAction::query()->whereIn('id', $ids)->where('is_active', true)->get()->keyBy('id');
        $conditionCodes = [];
        $categories = [];
        foreach ($actions as $action) {
            $model = $found->get($action['id']);
            if (! $model || $model->category !== $action['category'] || $model->category === PmAction::CATEGORY_LEGACY) {
                throw ValidationException::withMessages(['actions' => 'Pilih Action aktif yang sudah diklasifikasikan sesuai kategorinya.']);
            }
            $categories[$model->category] = true;
            if ($model->category === PmAction::CATEGORY_CONDITION) {
                $conditionCodes[] = $model->semantic_code;
            }
        }

        sort($conditionCodes);
        $requiredCodes = PmAction::CONDITION_CODES;
        sort($requiredCodes);
        if (! isset($categories[PmAction::CATEGORY_CONDITION]) || $conditionCodes !== $requiredCodes) {
            throw ValidationException::withMessages(['actions' => 'Preset harus memiliki Condition OK dan NG.']);
        }
    }

    /**
     * Mengganti seluruh pivot dalam transaction agar pertukaran posisi tidak melanggar unique key.
     *
     * @param  array<int,array{id:int,category:string}>  $actions
     */
    private function syncActions(PmActionPreset $preset, array $actions): void
    {
        $preset->actions()->detach();
        foreach ($actions as $position => $action) {
            $preset->actions()->attach($action['id'], [
                'category' => $action['category'],
                'position' => $position + 1,
            ]);
        }
    }

    /** @return array{preset_name:string,description:?string,is_active:bool,actions:array<int,array{id:int,category:string,position:int}>} */
    private function auditValues(PmActionPreset $preset): array
    {
        return [
            'preset_name' => $preset->preset_name,
            'description' => $preset->description,
            'is_active' => (bool) $preset->is_active,
            'actions' => $preset->actions()->orderByPivot('position')->get()->map(fn (PmAction $action): array => [
                'id' => $action->id,
                'category' => $action->pivot->category,
                'position' => $action->pivot->position,
            ])->all(),
        ];
    }

    /** @param array{preset_name:string,description:?string,is_active:bool,actions:array<int,array{id:int,category:string,position:int}>}|null $oldValues */
    private function log(Request $request, string $event, PmActionPreset $preset, ?array $oldValues): void
    {
        $this->activityLog->log(
            request: $request,
            moduleName: 'master_action_preset',
            action: $event,
            description: sprintf('%s Preset Action %s', ucfirst($event), $preset->preset_name),
            tableName: 'pm_action_presets',
            recordId: $preset->id,
            oldValues: $oldValues,
            newValues: $this->auditValues($preset),
        );
    }

    /** Menyelaraskan perubahan status bersamaan dan menjaga audit tetap atomik dalam transaction. */
    public function toggle(Request $request, PmActionPreset $preset): void
    {
        DB::transaction(function () use ($request, $preset): void {
            $locked = PmActionPreset::query()->whereKey($preset->id)->lockForUpdate()->firstOrFail();
            $oldValues = $this->auditValues($locked);
            $locked->update(['is_active' => ! $locked->is_active]);
            $this->log($request, $locked->is_active ? 'activate' : 'deactivate', $locked, $oldValues);
        });
    }
}
