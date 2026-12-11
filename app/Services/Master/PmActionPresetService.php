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

    /** @param array{preset_name:string,description?:?string,actions:array<int,array{id:int,semantic_code:?string}>} $data */
    public function create(Request $request, array $data): PmActionPreset
    {
        return DB::transaction(function () use ($request, $data): PmActionPreset {
            $lockedActions = $this->lockActions($data['actions']);
            $this->validateActions($data['actions'], $lockedActions);
            $preset = PmActionPreset::query()->create([
                'preset_name' => trim($data['preset_name']),
                'description' => $data['description'] ?? null,
            ]);
            $members = $this->syncActions($preset, $data['actions'], $lockedActions);
            $this->log($request, 'create', $preset, null, $members);

            return $preset;
        }, attempts: 3);
    }

    /** @param array{preset_name:string,description?:?string,actions:array<int,array{id:int,semantic_code:?string}>} $data */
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
            $appliedActions = $this->syncActions($locked, $data['actions'], $lockedActions);
            $this->log($request, 'update', $locked, $oldValues, $appliedActions);

            return $locked;
        }, attempts: 3);
    }

    /** Memastikan anggota aktif sesuai kategori tersimpan dan penilaian pivot. */
    private function validateActions(array $actions, Collection $lockedActions): void
    {
        if ($actions === []) {
            throw ValidationException::withMessages(['actions' => 'Pilih minimal satu Action.']);
        }

        $conditionCodes = [];
        $hasCondition = false;
        $seenIds = [];
        foreach ($actions as $action) {
            $actionId = (int) $action['id'];
            if (isset($seenIds[$actionId])) {
                throw ValidationException::withMessages(['actions' => 'Action yang sama tidak boleh dipilih lebih dari satu kali.']);
            }
            $seenIds[$actionId] = true;

            $model = $lockedActions->get($actionId);
            if (! $model || ! $model->is_active || ! in_array($model->category, [PmAction::CATEGORY_CONDITION, PmAction::CATEGORY_MAINTENANCE], true)) {
                throw ValidationException::withMessages(['actions' => 'Pilih Action aktif yang sudah diklasifikasikan sesuai kategorinya.']);
            }

            if ($model->category === PmAction::CATEGORY_CONDITION) {
                $hasCondition = true;
                if (! in_array($action['semantic_code'], PmAction::CONDITION_CODES, true)) {
                    throw ValidationException::withMessages(['actions' => 'Setiap Condition harus memiliki penilaian OK atau NG.']);
                }
                $conditionCodes[] = $action['semantic_code'];
            } elseif ($action['semantic_code'] !== null) {
                throw ValidationException::withMessages(['actions' => 'Action Maintenance tidak boleh memiliki penilaian.']);
            }
        }

        if ($hasCondition && (! in_array('ok', $conditionCodes, true) || ! in_array('ng', $conditionCodes, true))) {
            throw ValidationException::withMessages(['actions' => 'Kelompok Condition harus memiliki minimal satu penilaian OK dan satu NG.']);
        }
    }

    /**
     * Mengunci semua Action terkait menurut ID agar validasi dan perubahan
     * keanggotaan preset terserialisasi dengan deaktivasi serta perubahan semantik.
     *
     * @param  array<int,array{id:int,semantic_code:?string}>  $actions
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
     * @return array<int,array{id:int,category:string,position:int,semantic_code:?string}>
     */
    private function lockMembers(PmActionPreset $preset): array
    {
        return DB::table('pm_action_preset_actions')
            ->where('pm_action_preset_id', $preset->id)
            ->orderBy('pm_action_id')
            ->lockForUpdate()
            ->get(['pm_action_id as id', 'category', 'position', 'semantic_code'])
            ->map(fn (object $member): array => ['id' => (int) $member->id, 'category' => $member->category, 'position' => (int) $member->position, 'semantic_code' => $member->semantic_code])
            ->all();
    }

    /**
     * Mengganti seluruh pivot dalam transaction agar pertukaran posisi tidak melanggar unique key.
     * Kategori diambil dari record Action terkunci, bukan dari request.
     *
     * @param  array<int,array{id:int,semantic_code:?string}>  $actions
     * @param  Collection<int,PmAction>  $lockedActions
     * @return array<int,array{id:int,category:string,position:int,semantic_code:?string}>
     */
    private function syncActions(PmActionPreset $preset, array $actions, Collection $lockedActions): array
    {
        $preset->actions()->detach();
        $members = [];
        foreach ($actions as $position => $action) {
            $category = $lockedActions->get($action['id'])->category;
            $preset->actions()->attach($action['id'], [
                'category' => $category,
                'position' => $position + 1,
                'semantic_code' => $action['semantic_code'],
            ]);
            $members[] = ['id' => $action['id'], 'category' => $category, 'position' => $position + 1, 'semantic_code' => $action['semantic_code']];
        }

        return $members;
    }

    private function auditValues(PmActionPreset $preset, ?array $members = null): array
    {
        $orderedMembers = collect($members ?? $this->lockMembers($preset))
            ->sortBy('position')
            ->values()
            ->all();

        return [
            'preset_name' => $preset->preset_name,
            'description' => $preset->description,
            'is_active' => (bool) $preset->is_active,
            'actions' => $orderedMembers,
        ];
    }

    /** @param array{preset_name:string,description:?string,is_active:bool,actions:array<int,array{id:int,category:string,position:int,semantic_code:?string}>}|null $oldValues */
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
                // Penilaian reaktivasi wajib berasal dari pivot terkunci; Condition
                // dengan penilaian NULL harus dikoreksi Admin lebih dulu.
                $actions = array_map(fn (array $member): array => [
                    'id' => $member['id'],
                    'semantic_code' => $member['semantic_code'],
                ], $lockedMembers);
                $this->validateActions($actions, $lockedActions);
            }
            $locked->update(['is_active' => ! $locked->is_active]);
            $this->log($request, $locked->is_active ? 'activate' : 'deactivate', $locked, $oldValues, $lockedMembers);
        }, attempts: 3);
    }
}
