<?php

namespace App\Services\Master;

use App\Models\PmAction;
use App\Models\PmActionPreset;
use App\Services\Auth\ActivityLogService;
use Illuminate\Database\Eloquent\Collection;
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
            $lockedActions = $this->lockActions($data['actions']);
            $this->validateActions($data['actions'], $lockedActions);
            $preset = PmActionPreset::query()->create([
                'preset_name' => trim($data['preset_name']),
                'description' => $data['description'] ?? null,
            ]);
            $members = $this->syncActions($preset, $data['actions']);
            $this->log($request, 'create', $preset, null, $members);

            return $preset;
        }, attempts: 3);
    }

    /** @param array{preset_name:string,description?:?string,actions:array<int,array{id:int,category:string}>} $data */
    public function update(Request $request, PmActionPreset $preset, array $data): PmActionPreset
    {
        $candidateMemberIds = $this->memberIds($preset);

        return DB::transaction(function () use ($request, $preset, $data, $candidateMemberIds): PmActionPreset {
            // Snapshot terkunci di bawah menjadi sumber kebenaran; ID di atas
            // hanya menentukan Action yang harus dikunci lebih dulu.
            $lockedActions = $this->lockActions($data['actions'], $candidateMemberIds);
            $locked = PmActionPreset::query()->whereKey($preset->id)->lockForUpdate()->firstOrFail();
            $lockedMembers = $this->lockMembers($locked);
            if (array_diff(array_column($lockedMembers, 'id'), $lockedActions->keys()->all()) !== []) {
                throw ValidationException::withMessages(['actions' => 'Keanggotaan Preset berubah bersamaan. Muat ulang lalu coba lagi.']);
            }
            $oldValues = $this->auditValues($locked, $lockedMembers);
            $this->validateActions($data['actions'], $lockedActions);
            $locked->update([
                'preset_name' => trim($data['preset_name']),
                'description' => $data['description'] ?? null,
            ]);
            $appliedActions = $this->syncActions($locked, $data['actions']);
            $this->log($request, 'update', $locked, $oldValues, $appliedActions);

            return $locked;
        }, attempts: 3);
    }

    /** Memastikan preset memuat Condition OK dan NG; Maintenance boleh tidak ada. */
    private function validateActions(array $actions, Collection $lockedActions): void
    {
        $conditionCodes = [];
        $categories = [];
        foreach ($actions as $action) {
            $model = $lockedActions->get($action['id']);
            if (! $model || ! $model->is_active || $model->category !== $action['category'] || $model->category === PmAction::CATEGORY_LEGACY) {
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
     * Mengunci semua Action terkait menurut ID agar validasi dan perubahan
     * keanggotaan preset terserialisasi dengan deaktivasi serta perubahan semantik.
     *
     * @param  array<int,array{id:int,category:string}>  $actions
     * @param  array<int,int>  $additionalIds
     */
    private function lockActions(array $actions, array $additionalIds = []): Collection
    {
        $ids = array_values(array_unique([...array_column($actions, 'id'), ...$additionalIds]));
        sort($ids, SORT_NUMERIC);

        return PmAction::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** @return array<int,int> */
    private function memberIds(PmActionPreset $preset): array
    {
        return DB::table('pm_action_preset_actions')->where('pm_action_preset_id', $preset->id)->orderBy('pm_action_id')->pluck('pm_action_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Pivot dikunci setelah Action dan Preset sehingga validasi reaktivasi dan audit memakai satu snapshot membership yang sama.
     *
     * @return array<int,array{id:int,category:string,position:int}>
     */
    private function lockMembers(PmActionPreset $preset): array
    {
        return DB::table('pm_action_preset_actions')
            ->where('pm_action_preset_id', $preset->id)
            ->orderBy('pm_action_id')
            ->lockForUpdate()
            ->get(['pm_action_id as id', 'category', 'position'])
            ->map(fn (object $member): array => ['id' => (int) $member->id, 'category' => $member->category, 'position' => (int) $member->position])
            ->all();
    }

    /**
     * Mengganti seluruh pivot dalam transaction agar pertukaran posisi tidak melanggar unique key.
     *
     * @param  array<int,array{id:int,category:string}>  $actions
     * @return array<int,array{id:int,category:string,position:int}>
     */
    private function syncActions(PmActionPreset $preset, array $actions): array
    {
        $preset->actions()->detach();
        $members = [];
        foreach ($actions as $position => $action) {
            $preset->actions()->attach($action['id'], [
                'category' => $action['category'],
                'position' => $position + 1,
            ]);
            $members[] = ['id' => $action['id'], 'category' => $action['category'], 'position' => $position + 1];
        }

        return $members;
    }

    /** @param array<int,array{id:int,category:string,position:int}>|null $members */
    private function auditValues(PmActionPreset $preset, ?array $members = null): array
    {
        return [
            'preset_name' => $preset->preset_name,
            'description' => $preset->description,
            'is_active' => (bool) $preset->is_active,
            'actions' => $members ?? $this->lockMembers($preset),
        ];
    }

    /** @param array{preset_name:string,description:?string,is_active:bool,actions:array<int,array{id:int,category:string,position:int}>}|null $oldValues */
    private function log(Request $request, string $event, PmActionPreset $preset, ?array $oldValues, ?array $members = null): void
    {
        $this->activityLog->log(
            request: $request,
            moduleName: 'master_action_preset',
            action: $event,
            description: sprintf('%s Preset Action %s', ucfirst($event), $preset->preset_name),
            tableName: 'pm_action_presets',
            recordId: $preset->id,
            oldValues: $oldValues,
            newValues: $this->auditValues($preset, $members),
        );
    }

    /** Menyelaraskan status preset serta anggotanya dan menjaga audit tetap atomik. */
    public function toggle(Request $request, PmActionPreset $preset): void
    {
        $candidateMemberIds = $this->memberIds($preset);

        DB::transaction(function () use ($request, $preset, $candidateMemberIds): void {
            $lockedActions = $this->lockActions([], $candidateMemberIds);
            $locked = PmActionPreset::query()->whereKey($preset->id)->lockForUpdate()->firstOrFail();
            $lockedMembers = $this->lockMembers($locked);
            if (array_diff(array_column($lockedMembers, 'id'), $lockedActions->keys()->all()) !== []) {
                throw ValidationException::withMessages(['actions' => 'Keanggotaan Preset berubah bersamaan. Muat ulang lalu coba lagi.']);
            }

            $oldValues = $this->auditValues($locked, $lockedMembers);
            if (! $locked->is_active) {
                $actions = array_map(fn (array $member): array => [
                    'id' => $member['id'],
                    'category' => $member['category'],
                ], $lockedMembers);
                $this->validateActions($actions, $lockedActions);
            }
            $locked->update(['is_active' => ! $locked->is_active]);
            $this->log($request, $locked->is_active ? 'activate' : 'deactivate', $locked, $oldValues, $lockedMembers);
        }, attempts: 3);
    }
}
