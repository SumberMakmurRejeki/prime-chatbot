<?php

namespace App\Services\PM;

use App\Models\PmAction;
use App\Models\PmExecutionItem;
use App\Models\PmExecutionItemActionResult;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Validasi dan persistensi hasil Standard contextual PM Executor V2.
 *
 * Seluruh keputusan diambil dari definisi yang dibekukan pada item execution,
 * bukan dari Master Action atau Standard terkini. Pemanggil bertanggung jawab
 * atas transaction boundary dan lock execution.
 */
class PmContextualResultService
{
    public function __construct(
        protected PmExecutionHistoryService $historyService,
    ) {}

    /**
     * Kontrak backend untuk frontend contextual V2.
     *
     * @param  Collection<int, PmExecutionItemActionResult>|null  $rows
     * @return array{version:string,selection_mode:string,condition_actions:array<int,array<string,mixed>>,maintenance_actions:array<int,array<string,mixed>>,result:array{condition_action_id:?int,condition_semantic_code:?string,maintenance_state:?string,maintenance_action_ids:array<int,int>}}
     */
    public function present(PmExecutionItem $item, ?Collection $rows = null): array
    {
        $rows ??= $item->actionResults()->get();
        $state = $this->state($item, $rows);
        $condition = $this->findFrozenAction($item, PmAction::CATEGORY_CONDITION, $state['condition_action_id']);

        return [
            'version' => 'v2',
            'selection_mode' => 'contextual',
            'condition_actions' => $this->presentActions($item->frozenActions(PmAction::CATEGORY_CONDITION)),
            'maintenance_actions' => $this->presentActions($item->frozenActions(PmAction::CATEGORY_MAINTENANCE)),
            'result' => [
                'condition_action_id' => $state['condition_action_id'],
                'condition_semantic_code' => $condition['semantic_code'] ?? null,
                'maintenance_state' => $state['maintenance_state'],
                'maintenance_action_ids' => $state['maintenance_action_ids'],
            ],
        ];
    }

    /**
     * Terapkan satu entri execution_contextual terhadap item beku.
     *
     * @param  Collection<int, PmExecutionItemActionResult>  $rows
     * @return array{changed:bool,changes:array<int,array{field_name:string,old_value:?string,new_value:?string,change_note:string}>,condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}
     *
     * @throws ValidationException
     */
    public function apply(PmExecutionItem $item, array $submitted, Collection $rows, bool $submitting, string $changeNote, bool $confirmMaintenanceNone = false, bool $normalizeMissingMaintenance = true): array
    {
        [$oldState, $newState] = $this->resolveCandidate($item, $submitted, $rows, $submitting, $confirmMaintenanceNone, $normalizeMissingMaintenance);

        if ($oldState === $newState) {
            return ['changed' => false, 'changes' => [], ...$newState];
        }

        $this->persistState($item, $oldState, $newState);

        return [
            'changed' => true,
            'changes' => [[
                'field_name' => $this->historyService->formatHistoryFieldName(
                    'result',
                    $item->pm_checksheet_part_id,
                    $item->pm_checksheet_standard_id,
                    $item->id,
                    $item->part_name_snapshot,
                    $item->standard_name_snapshot,
                ),
                'old_value' => $this->display($item, $oldState),
                'new_value' => $this->display($item, $newState),
                'change_note' => $changeNote,
            ]],
            ...$newState,
        ];
    }

    /**
     * Validasi kandidat Submit tanpa menulis apa pun.
     *
     * Pre-pass transaksi memastikan konversi implicit none, bentuk payload,
     * dan requiredness terbukti sebelum item atau catatan disimpan.
     *
     * @param  Collection<int, PmExecutionItemActionResult>  $rows
     *
     * @throws ValidationException
     */
    public function validateSubmitCandidate(PmExecutionItem $item, array $submitted, Collection $rows, bool $confirmMaintenanceNone): void
    {
        $this->resolveCandidate($item, $submitted, $rows, true, $confirmMaintenanceNone);
    }

    /**
     * Bentuk state kandidat dari state tersimpan dan payload tanpa persistensi.
     *
     * @param  Collection<int, PmExecutionItemActionResult>  $rows
     * @return array{0: array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}, 1: array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}}
     *
     * @throws ValidationException
     */
    private function resolveCandidate(PmExecutionItem $item, array $submitted, Collection $rows, bool $submitting, bool $confirmMaintenanceNone, bool $normalizeMissingMaintenance = true): array
    {
        if (! $item->isFrozenContextual()) {
            throw ValidationException::withMessages([
                "execution_contextual.{$item->id}" => 'Item ini bukan Standard contextual yang dibekukan.',
            ]);
        }

        $field = "execution_contextual.{$item->id}";
        $this->assertEntryKeys($submitted, $field, ['condition_action_id', 'maintenance']);

        $oldState = $this->state($item, $rows);
        $newState = $oldState;

        $hasCondition = $item->frozenActions(PmAction::CATEGORY_CONDITION) !== [];
        $hasMaintenance = $item->frozenActions(PmAction::CATEGORY_MAINTENANCE) !== [];

        if (array_key_exists('condition_action_id', $submitted)) {
            if (! $hasCondition) {
                throw ValidationException::withMessages([
                    $field.'.condition_action_id' => 'Kategori Condition tidak tersedia pada definisi Standard yang dibekukan.',
                ]);
            }

            $newState['condition_action_id'] = $this->resolveConditionActionId($item, $submitted['condition_action_id'], $field);
        }

        if (array_key_exists('maintenance', $submitted)) {
            if (! $hasMaintenance) {
                throw ValidationException::withMessages([
                    $field.'.maintenance' => 'Kategori Maintenance tidak tersedia pada definisi Standard yang dibekukan.',
                ]);
            }

            $maintenance = $submitted['maintenance'];
            if ($maintenance === null) {
                $newState['maintenance_state'] = null;
                $newState['maintenance_action_ids'] = [];
            } else {
                if (! is_array($maintenance)) {
                    throw ValidationException::withMessages([$field.'.maintenance' => 'Payload Maintenance tidak valid.']);
                }

                $this->assertEntryKeys($maintenance, $field.'.maintenance', ['state', 'action_ids']);

                $state = $maintenance['state'] ?? null;
                if (! in_array($state, ['performed', 'none'], true)) {
                    throw ValidationException::withMessages([
                        $field.'.maintenance.state' => 'Status Maintenance harus performed atau none.',
                    ]);
                }

                $actionIds = $this->resolveMaintenanceActionIds($item, $maintenance['action_ids'] ?? [], $field);

                if ($state === 'none' && $actionIds !== []) {
                    throw ValidationException::withMessages([
                        $field.'.maintenance.action_ids' => 'Maintenance none tidak boleh memiliki Action ID.',
                    ]);
                }

                if ($state === 'performed' && $actionIds === []) {
                    throw ValidationException::withMessages([
                        $field.'.maintenance.action_ids' => 'Maintenance performed wajib memiliki minimal satu Action ID.',
                    ]);
                }

                $newState['maintenance_state'] = $state;
                $newState['maintenance_action_ids'] = $actionIds;
            }
        }

        // Konsistensi kombinasi hasil berlaku untuk Draft maupun Submit.
        // Kelengkapan pemeriksaan wajib tetap diperiksa terpisah pada Submit.
        if ($hasCondition && $hasMaintenance) {
            $this->assertMixedCombinationConsistent($submitted, $oldState, $newState, $field);
        }

        if ($submitting) {
            if ($normalizeMissingMaintenance) {
                $newState = $this->applySubmitMaintenancePolicy($item, $newState);
            }
            $this->assertRequiredAnswered($item, $newState['condition_action_id'], $newState['maintenance_state']);
        }

        return [$oldState, $newState];
    }

    /**
     * State hasil contextual yang tersimpan.
     *
     * @param  Collection<int, PmExecutionItemActionResult>  $rows
     * @return array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}
     */
    public function state(PmExecutionItem $item, Collection $rows): array
    {
        $conditionRow = $rows->first(
            static fn (PmExecutionItemActionResult $row): bool => $row->action_category_snapshot === PmAction::CATEGORY_CONDITION,
        );

        $maintenanceIds = $rows
            ->filter(static fn (PmExecutionItemActionResult $row): bool => $row->action_category_snapshot === PmAction::CATEGORY_MAINTENANCE)
            ->sortBy('option_position_snapshot')
            ->pluck('action_id_snapshot')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $maintenanceState = $item->maintenance_state;
        if ($maintenanceState === null && $maintenanceIds !== []) {
            $maintenanceState = 'performed';
        }

        return [
            'condition_action_id' => $conditionRow?->action_id_snapshot !== null ? (int) $conditionRow->action_id_snapshot : null,
            'maintenance_state' => $maintenanceState,
            'maintenance_action_ids' => $maintenanceIds,
        ];
    }

    /**
     * Kebijakan Mixed saat Submit.
     *
     * Submit dengan Condition terisi mengonversi Maintenance yang belum dijawab
     * menjadi none. Optional Mixed yang kosong seluruhnya tetap unanswered.
     *
     * @param  array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}  $state
     * @return array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}
     *
     * @throws ValidationException
     */
    private function applySubmitMaintenancePolicy(PmExecutionItem $item, array $state): array
    {
        if (! $this->requiresImplicitMaintenanceNone($item, $state)) {
            return $state;
        }

        $state['maintenance_state'] = 'none';
        $state['maintenance_action_ids'] = [];

        return $state;
    }

    /**
     * Konversi implicit none hanya untuk Mixed yang Condition-nya sudah dijawab
     * dan kategori Maintenance tersedia tetapi belum memiliki tindakan.
     *
     * @param  array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}  $state
     */
    private function requiresImplicitMaintenanceNone(PmExecutionItem $item, array $state): bool
    {
        return $item->frozenActions(PmAction::CATEGORY_CONDITION) !== []
            && $item->frozenActions(PmAction::CATEGORY_MAINTENANCE) !== []
            && $state['condition_action_id'] !== null
            && $state['maintenance_state'] === null
            && $state['maintenance_action_ids'] === [];
    }

    /**
     * Tolak kombinasi Maintenance performed tanpa Condition pada Mixed Standard.
     *
     * Validasi memakai state hasil merge payload dengan state tersimpan, bukan
     * hanya field request, agar partial update tidak melewati aturan. Pesan
     * dibedakan ketika Operator secara eksplisit menghapus Condition yang masih
     * memiliki Maintenance terpilih.
     *
     * @param  array<string, mixed>  $submitted
     * @param  array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}  $oldState
     * @param  array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}  $newState
     *
     * @throws ValidationException
     */
    private function assertMixedCombinationConsistent(array $submitted, array $oldState, array $newState, string $field): void
    {
        if ($newState['maintenance_state'] !== 'performed' || $newState['condition_action_id'] !== null) {
            return;
        }

        // Condition dihapus eksplisit sementara Maintenance lama tetap terpilih.
        $clearedCondition = array_key_exists('condition_action_id', $submitted)
            && $submitted['condition_action_id'] === null
            && $oldState['condition_action_id'] !== null;

        throw ValidationException::withMessages([
            $field.'.condition_action_id' => $clearedCondition
                ? 'Hapus tindakan perawatan terlebih dahulu sebelum menghapus kondisi.'
                : 'Pilih kondisi terlebih dahulu sebelum memilih tindakan perawatan.',
        ]);
    }

    /**
     * Kebijakan Mixed: Condition wajib terisi pada Required Mixed, Maintenance
     * yang kosong dikonversi menjadi none saat Submit, dan Maintenance tidak
     * boleh ada tanpa Condition. Optional Mixed yang kosong tetap unanswered.
     *
     * @throws ValidationException
     */
    public function assertRequiredAnswered(PmExecutionItem $item, ?int $conditionActionId, ?string $maintenanceState): void
    {
        $hasCondition = $item->frozenActions(PmAction::CATEGORY_CONDITION) !== [];
        $hasMaintenance = $item->frozenActions(PmAction::CATEGORY_MAINTENANCE) !== [];
        $field = "execution_contextual.{$item->id}";

        if ($hasCondition && $hasMaintenance) {
            if ($conditionActionId !== null) {
                return;
            }

            if ($maintenanceState === null && ! $item->is_required_snapshot) {
                return;
            }

            if ($maintenanceState === null) {
                throw ValidationException::withMessages([
                    $field => sprintf('Standard "%s" wajib diisi.', $item->standard_name_snapshot),
                ]);
            }

            throw ValidationException::withMessages([
                $field.'.condition_action_id' => sprintf('Condition Standard "%s" wajib dipilih sebelum Maintenance diisi.', $item->standard_name_snapshot),
            ]);
        }

        if ($hasCondition && $item->is_required_snapshot && $conditionActionId === null) {
            throw ValidationException::withMessages([
                $field.'.condition_action_id' => sprintf('Condition Standard "%s" wajib dipilih.', $item->standard_name_snapshot),
            ]);
        }

        if ($hasMaintenance && $item->is_required_snapshot && $maintenanceState === null) {
            throw ValidationException::withMessages([
                $field.'.maintenance.state' => sprintf('Maintenance Standard "%s" wajib diisi.', $item->standard_name_snapshot),
            ]);
        }
    }

    /**
     * Simpan state contextual tanpa mengubah kategori yang tidak berubah.
     *
     * Explicit clear Maintenance hanya mengganti hasil Maintenance dan tidak
     * menyentuh Condition. Penambahan Condition menggeser posisi Maintenance
     * sehingga kedua kategori ditulis ulang; penghapusan Condition hanya
     * mengganti Condition dan mempertahankan baris Maintenance.
     *
     * @param  array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}  $oldState
     * @param  array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}  $newState
     */
    private function persistState(PmExecutionItem $item, array $oldState, array $newState): void
    {
        $rewriteCondition = $oldState['condition_action_id'] !== $newState['condition_action_id'];
        $rewriteMaintenance = $oldState['maintenance_state'] !== $newState['maintenance_state']
            || $oldState['maintenance_action_ids'] !== $newState['maintenance_action_ids'];

        // Penambahan Condition membutuhkan pergeseran posisi Maintenance;
        // penghapusannya tidak mengharuskan rewrite baris Maintenance.
        if ($oldState['condition_action_id'] === null && $newState['condition_action_id'] !== null) {
            $rewriteMaintenance = true;
        }

        $conditionRow = null;
        $storedPosition = 0;
        $condition = $this->findFrozenAction($item, PmAction::CATEGORY_CONDITION, $newState['condition_action_id']);

        if ($condition !== null) {
            $conditionRow = $this->resultRow($condition, PmAction::CATEGORY_CONDITION, $condition['semantic_code'], ++$storedPosition);
        }

        $maintenanceRows = [];
        foreach ($newState['maintenance_action_ids'] as $actionId) {
            $action = $this->findFrozenAction($item, PmAction::CATEGORY_MAINTENANCE, $actionId);
            if ($action === null) {
                throw ValidationException::withMessages([
                    "execution_contextual.{$item->id}" => 'Action Maintenance tidak ada dalam definisi beku.',
                ]);
            }

            $maintenanceRows[] = $this->resultRow($action, PmAction::CATEGORY_MAINTENANCE, null, ++$storedPosition);
        }

        // Hanya kategori yang berubah yang diganti; hasil legacy multiple tidak disentuh.
        $categories = [];
        if ($rewriteCondition) {
            $categories[] = PmAction::CATEGORY_CONDITION;
        }
        if ($rewriteMaintenance) {
            $categories[] = PmAction::CATEGORY_MAINTENANCE;
        }
        if ($categories !== []) {
            $item->actionResults()
                ->whereIn('action_category_snapshot', $categories)
                ->delete();
        }

        if ($rewriteCondition && $conditionRow !== null) {
            $item->actionResults()->create($conditionRow);
        }
        if ($rewriteMaintenance && $maintenanceRows !== []) {
            $item->actionResults()->createMany($maintenanceRows);
        }

        $item->forceFill([
            'action_value' => null,
            'maintenance_state' => $newState['maintenance_state'],
        ]);
        if ($item->isDirty()) {
            $item->save();
        }
    }

    /**
     * Baris child contextual memakai posisi dan hash yang unik per item,
     * sehingga label atau posisi yang sama antar kategori tidak melanggar
     * unique index legacy. Urutan display tetap mengikuti kategori.
     *
     * @param  array{action_id:?int,label:string,category:string,semantic_code:?string,position:int}  $action
     * @return array<string, mixed>
     */
    private function resultRow(array $action, string $category, ?string $semantic, int $storedPosition): array
    {
        return [
            'selected_label_snapshot' => $action['label'],
            'selected_label_identity_hash' => hash('sha256', $category.'|'.$action['label']),
            'option_position_snapshot' => $storedPosition,
            'action_id_snapshot' => $action['action_id'],
            'action_category_snapshot' => $category,
            'condition_semantic_snapshot' => $semantic,
        ];
    }

    private function resolveConditionActionId(PmExecutionItem $item, mixed $raw, string $field): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $actionId = $this->normalizeActionId($raw, $field.'.condition_action_id');
        $action = $this->findFrozenAction($item, PmAction::CATEGORY_CONDITION, $actionId);

        if ($action === null) {
            throw ValidationException::withMessages([
                $field.'.condition_action_id' => 'Condition Action bukan anggota Standard yang dibekukan.',
            ]);
        }

        if (! in_array($action['semantic_code'], PmAction::CONDITION_CODES, true)) {
            throw ValidationException::withMessages([
                $field.'.condition_action_id' => 'Condition Action tidak memiliki semantic ok atau ng.',
            ]);
        }

        return $actionId;
    }

    /**
     * @return array<int, int>
     */
    private function resolveMaintenanceActionIds(PmExecutionItem $item, mixed $raw, string $field): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (! is_array($raw)) {
            throw ValidationException::withMessages([$field.'.maintenance.action_ids' => 'Action ID Maintenance harus berupa array.']);
        }

        $selected = [];
        foreach ($raw as $value) {
            $actionId = $this->normalizeActionId($value, $field.'.maintenance.action_ids');
            if ($this->findFrozenAction($item, PmAction::CATEGORY_MAINTENANCE, $actionId) === null) {
                throw ValidationException::withMessages([
                    $field.'.maintenance.action_ids' => 'Action Maintenance bukan anggota Standard yang dibekukan.',
                ]);
            }
            if (isset($selected[$actionId])) {
                throw ValidationException::withMessages([
                    $field.'.maintenance.action_ids' => 'Action ID Maintenance tidak boleh duplikat.',
                ]);
            }
            $selected[$actionId] = true;
        }

        $ids = array_keys($selected);
        usort($ids, fn (int $left, int $right): int => $this->frozenPosition($item, PmAction::CATEGORY_MAINTENANCE, $left)
            <=> $this->frozenPosition($item, PmAction::CATEGORY_MAINTENANCE, $right));

        return $ids;
    }

    private function normalizeActionId(mixed $raw, string $field): int
    {
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }

        if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        throw ValidationException::withMessages([$field => 'Action ID tidak valid.']);
    }

    /**
     * @return array{action_id:?int,label:string,category:string,semantic_code:?string,position:int}|null
     */
    private function findFrozenAction(PmExecutionItem $item, string $category, ?int $actionId): ?array
    {
        if ($actionId === null) {
            return null;
        }

        foreach ($item->frozenActions($category) as $action) {
            if ((int) ($action['action_id'] ?? 0) === $actionId) {
                return $action;
            }
        }

        return null;
    }

    private function frozenPosition(PmExecutionItem $item, string $category, int $actionId): int
    {
        return (int) ($this->findFrozenAction($item, $category, $actionId)['position'] ?? PHP_INT_MAX);
    }

    /**
     * @param  array<int, array{action_id:?int,label:string,category:string,semantic_code:?string,position:int}>  $actions
     * @return array<int, array{action_id:?int,label:string,semantic_code:?string}>
     */
    private function presentActions(array $actions): array
    {
        return array_map(static fn (array $action): array => [
            'action_id' => $action['action_id'],
            'label' => $action['label'],
            'semantic_code' => $action['semantic_code'],
        ], $actions);
    }

    /**
     * @param  array<int, string>  $allowed
     *
     * @throws ValidationException
     */
    private function assertEntryKeys(array $value, string $field, array $allowed): void
    {
        if (array_diff(array_keys($value), $allowed) !== []) {
            throw ValidationException::withMessages([$field => 'Payload contextual mengandung field yang tidak diizinkan.']);
        }
    }

    /**
     * @param  array{condition_action_id:?int,maintenance_state:?string,maintenance_action_ids:array<int,int>}  $state
     */
    private function display(PmExecutionItem $item, array $state): ?string
    {
        $condition = $this->findFrozenAction($item, PmAction::CATEGORY_CONDITION, $state['condition_action_id'])['label'] ?? null;
        $maintenance = null;

        if ($state['maintenance_state'] !== null) {
            $labels = [];
            foreach ($state['maintenance_action_ids'] as $actionId) {
                $labels[] = $this->findFrozenAction($item, PmAction::CATEGORY_MAINTENANCE, $actionId)['label'] ?? (string) $actionId;
            }
            $maintenance = [
                'state' => $state['maintenance_state'],
                'actions' => $labels,
            ];
        }

        if ($condition === null && $maintenance === null) {
            return null;
        }

        return json_encode([
            'condition' => $condition,
            'maintenance' => $maintenance,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
