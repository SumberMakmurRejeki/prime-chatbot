<?php

namespace App\Services\PM;

use App\Models\Location;
use App\Models\Machine;
use App\Models\PmAction;
use App\Models\PmExecution;
use App\Models\PmExecutionItem;
use App\Models\PmExecutionItemActionResult;
use App\Models\PmExecutionMedia;
use App\Models\PmScheduleDate;
use App\Models\PrimeNotification;
use App\Models\User;
use App\Services\Auth\ActivityLogService;
use App\Services\Master\PmActionService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PmReviewService
{
    public function __construct(
        protected PmWarningService $warningService,
        protected PmExecutionHistoryService $historyService,
        protected PmActionService $actionService,
        protected ActivityLogService $activityLogService,
        protected PmContextualResultService $contextualResultService,
        protected PmExecutionPartNoteService $partNoteService,
    ) {}

    /**
     * Data halaman Review. Parameter kedua memisahkan kebutuhan Inertia V2
     * dari opsi Blade legacy agar query yang tidak dipakai tidak dijalankan.
     *
     * @return array{executions:LengthAwarePaginator,locations:mixed,machines?:Collection,parts?:Collection,pics?:Collection}
     */
    public function list(array $filters, bool $forInertia = false): array
    {
        $completeIdentitySql = $this->completeIdentitySql();

        $executions = PmExecution::query()
            ->leftJoin('pm_schedule_dates as psd', 'psd.id', '=', 'pm_executions.pm_schedule_date_id')
            ->select('pm_executions.*')
            ->with(['scheduleDate'])
            ->withCount(['items as warning_count' => fn ($query) => $query->where('is_warning', true)])
            ->when(! $forInertia, fn ($query) => $query->with('machine.location'))
            ->whereIn('pm_executions.status', ['waiting_review', 'approved'])
            ->when(($filters['search'] ?? '') !== '', function ($query) use ($filters, $completeIdentitySql): void {
                $search = trim((string) $filters['search']);
                $query->where(function ($subQuery) use ($search, $completeIdentitySql): void {
                    // Pencarian kode/nama mesin hanya memakai bundle identitas
                    // historis yang lengkap; snapshot parsial tidak dicampur
                    // dengan master live dan tidak boleh lolos sebagai match.
                    $subQuery->where(function ($machineQuery) use ($search, $completeIdentitySql): void {
                        $machineQuery->whereRaw($completeIdentitySql);
                        $machineQuery->where(function ($nameQuery) use ($search): void {
                            $nameQuery
                                ->where('pm_executions.machine_code_snapshot', 'like', "%{$search}%")
                                ->orWhere('pm_executions.machine_name_snapshot', 'like', "%{$search}%");
                        });
                    })->orWhere('pm_executions.operator_name_snapshot', 'like', "%{$search}%");
                });
            })
            ->when(($filters['status'] ?? '') !== '', fn ($query) => $query->where('pm_executions.status', (string) $filters['status']))
            ->when(true, function ($query) use ($filters, $completeIdentitySql): void {
                $locationToken = trim((string) ($filters['location'] ?? ''));
                if ($locationToken !== '') {
                    $decoded = json_decode($locationToken, true);
                    $code = is_array($decoded) && is_string($decoded['code'] ?? null) ? trim($decoded['code']) : '';
                    $name = is_array($decoded) && is_string($decoded['name'] ?? null) ? trim($decoded['name']) : '';
                    if ($code === '' || $name === '') {
                        // Token lokasi tidak valid tidak boleh dikoersi ke lokasi
                        // lain; hasil kosong lebih aman daripada filter salah.
                        $query->whereRaw('1 = 0');

                        return;
                    }

                    $query->whereRaw($completeIdentitySql)
                        ->whereRaw('TRIM(pm_executions.location_code_snapshot) = ?', [$code])
                        ->whereRaw('TRIM(pm_executions.location_name_snapshot) = ?', [$name]);

                    return;
                }

                $legacyLocationId = (int) ($filters['location_id'] ?? 0);
                if ($legacyLocationId > 0) {
                    $legacyCode = Location::query()->whereKey($legacyLocationId)->value('location_code');
                    if (! is_string($legacyCode) || trim($legacyCode) === '') {
                        $query->whereRaw('1 = 0');

                        return;
                    }

                    // Parameter numerik lama dipetakan ke kode snapshot, bukan
                    // lokasi mesin saat ini, agar hasil historis tetap konsisten.
                    $query->whereRaw($completeIdentitySql)
                        ->whereRaw('TRIM(pm_executions.location_code_snapshot) = ?', [trim($legacyCode)]);
                }
            })
            ->when(($filters['start_date'] ?? '') !== '', function ($query) use ($filters): void {
                $query->whereDate('psd.scheduled_date', '>=', (string) $filters['start_date']);
            })
            ->when(($filters['end_date'] ?? '') !== '', function ($query) use ($filters): void {
                $query->whereDate('psd.scheduled_date', '<=', (string) $filters['end_date']);
            })
            ->when(true, function ($query) use ($filters, $completeIdentitySql): void {
                $sort = (string) ($filters['sort'] ?? '');
                $direction = ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

                if ($sort === 'scheduled_date') {
                    $query->orderBy('psd.scheduled_date', $direction);
                } elseif (in_array($sort, ['machine_code', 'machine_name'], true)) {
                    $column = 'pm_executions.'.$sort.'_snapshot';
                    // Snapshot parsial tidak ikut diurutkan seolah identitas
                    // lengkap; baris tersebut ditempatkan setelah bundle utuh.
                    $query->orderByRaw(
                        "CASE WHEN {$completeIdentitySql} THEN 0 ELSE 1 END ASC",
                    )->orderByRaw(
                        "CASE WHEN {$completeIdentitySql} THEN TRIM({$column}) END {$direction}",
                    );
                } elseif ($sort === 'operator') {
                    $query->orderBy('pm_executions.operator_name_snapshot', $direction);
                } elseif ($sort === 'submitted_at') {
                    $query->orderBy('pm_executions.submitted_at', $direction);
                }
            })
            ->orderByRaw("CASE WHEN pm_executions.status = 'waiting_review' THEN 0 ELSE 1 END")
            ->orderByDesc('pm_executions.submitted_at')
            ->orderByDesc('psd.scheduled_date')
            ->orderByDesc('pm_executions.id')
            ->paginate(10)
            ->withQueryString();

        $data = [
            'executions' => $executions,
            'locations' => $forInertia
                ? $this->historicalLocationOptions()
                : Location::query()->active()->orderBy('location_name')->get(['id', 'location_name']),
        ];

        if (! $forInertia) {
            $data['machines'] = Machine::query()->active()->orderBy('machine_code')->get(['id', 'machine_code', 'machine_name']);
            $data['parts'] = PmExecutionItem::query()->select('part_name_snapshot')->distinct()->orderBy('part_name_snapshot')->pluck('part_name_snapshot');
            $data['pics'] = PmExecution::query()->select('operator_name_snapshot')->whereNotNull('operator_name_snapshot')->distinct()->orderBy('operator_name_snapshot')->pluck('operator_name_snapshot');
        }

        return $data;
    }

    public function findOrFail(int $executionId): PmExecution
    {
        return PmExecution::query()
            ->with([
                'machine.location',
                'scheduleDate',
                'items' => fn ($query) => $query
                    ->with('actionResults')
                    ->orderBy('pm_checksheet_part_id')
                    ->orderBy('id'),
                'media' => fn ($query) => $query->orderByDesc('id'),
                'parts' => fn ($query) => $query->orderBy('position')->orderBy('id'),
                'history' => fn ($query) => $query->with('changer')->orderByDesc('changed_at')->orderByDesc('id'),
            ])
            ->findOrFail($executionId);
    }

    /**
     * Eager loading ringkas untuk halaman Edit V2: tanpa media dan histori,
     * tetapi tetap membawa actionResults yang dibutuhkan editor contextual.
     */
    public function findForEdit(int $executionId): PmExecution
    {
        return PmExecution::query()
            ->with([
                'scheduleDate',
                'items' => fn ($query) => $query
                    ->with('actionResults')
                    ->orderBy('pm_checksheet_part_id')
                    ->orderBy('id'),
                'parts' => fn ($query) => $query->orderBy('position')->orderBy('id'),
            ])
            ->findOrFail($executionId);
    }

    /**
     * Eligibility protected delete dipakai bersama oleh presenter dan guard
     * server-side agar tombol Delete tidak pernah lebih longgar dari backend.
     */
    public function canDelete(PmExecution $execution): bool
    {
        return ! in_array($execution->status, ['in_progress', 'waiting_review', 'approved'], true);
    }

    /** @return array<int, array{id:string,name:string,legacyId:?int}> */
    private function historicalLocationOptions(): array
    {
        $pairs = PmExecution::query()
            ->select(['location_code_snapshot', 'location_name_snapshot'])
            ->whereRaw($this->completeIdentitySql())
            ->whereIn('status', ['waiting_review', 'approved'])
            ->distinct()
            ->orderBy('location_name_snapshot')
            ->orderBy('location_code_snapshot')
            ->get();

        $codes = $pairs->pluck('location_code_snapshot')
            ->map(static fn ($code): string => trim((string) $code))
            ->unique()
            ->values()
            ->all();

        $currentIds = Location::query()
            ->whereIn('location_code', $codes)
            ->get(['id', 'location_code'])
            ->mapWithKeys(static fn (Location $location): array => [trim((string) $location->location_code) => (int) $location->id])
            ->all();

        $options = $pairs->map(function ($pair) use ($currentIds): array {
            $code = trim((string) $pair->location_code_snapshot);
            $name = trim((string) $pair->location_name_snapshot);

            return [
                'id' => $this->locationToken($code, $name),
                'name' => $name,
                'legacyId' => isset($currentIds[$code]) ? (int) $currentIds[$code] : null,
                '_code' => $code,
            ];
        })->values()->all();

        // Nama historis yang sama untuk kode berbeda tidak boleh terlihat
        // identik pada pilihan Admin; tampilkan kode sebagai pembeda.
        $nameCounts = array_count_values(array_column($options, 'name'));
        foreach ($options as &$option) {
            if (($nameCounts[$option['name']] ?? 0) > 1) {
                $option['name'] .= ' ('.$option['_code'].')';
            }
            unset($option['_code']);
        }
        unset($option);

        return $options;
    }

    private function locationToken(string $code, string $name): string
    {
        return json_encode(
            ['code' => $code, 'name' => $name],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private function completeIdentitySql(): string
    {
        return "pm_executions.machine_code_snapshot IS NOT NULL AND TRIM(pm_executions.machine_code_snapshot) <> ''"
            ." AND pm_executions.machine_name_snapshot IS NOT NULL AND TRIM(pm_executions.machine_name_snapshot) <> ''"
            ." AND pm_executions.location_code_snapshot IS NOT NULL AND TRIM(pm_executions.location_code_snapshot) <> ''"
            ." AND pm_executions.location_name_snapshot IS NOT NULL AND TRIM(pm_executions.location_name_snapshot) <> ''";
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    public function update(Request $request, PmExecution $execution, ?User $admin, array $payload, int $expectedRevision): void
    {
        DB::transaction(function () use ($request, $execution, $admin, $payload, $expectedRevision): void {
            // Kunci execution dan cek lifecycle/revision sebelum membaca item agar form lama
            // tidak dapat menimpa koreksi yang sudah tersimpan oleh admin lain.
            $execution = PmExecution::query()->lockForUpdate()->findOrFail($execution->id);

            $this->assertExpectedRevision($execution, $expectedRevision);

            // Review hanya boleh mengoreksi hasil yang sudah disubmit Operator.
            // Execution in_progress tetap milik Operator, sedangkan approved
            // adalah keputusan final yang tidak boleh dibuka kembali.
            if ($execution->status !== 'waiting_review') {
                throw ValidationException::withMessages([
                    'execution' => $execution->status === 'approved'
                        ? 'Hasil PM yang sudah approved tidak dapat diedit lagi.'
                        : 'Hanya hasil PM yang menunggu review yang dapat diedit.',
                ]);
            }

            $changes = [];
            $itemsById = $execution->items()->lockForUpdate()->get()->keyBy('id');

            // Baca semua baris hasil contextual sekali, terurut posisi beku,
            // agar apply tidak menjalankan query per item di dalam lock.
            $actionResultsByItem = PmExecutionItemActionResult::query()
                ->whereIn('pm_execution_item_id', $itemsById->keys()->all())
                ->orderBy('pm_execution_item_id')
                ->orderBy('option_position_snapshot')
                ->orderBy('id')
                ->get()
                ->groupBy('pm_execution_item_id');
            $changeNote = (string) $payload['change_note'];

            // submitted_at opsional: field absen tidak mengubah nilai tersimpan.
            // Bila dikirim eksplisit, nilainya wajib berupa tanggal nonblank.
            if (array_key_exists('submitted_at', $payload)) {
                $rawSubmittedAt = $payload['submitted_at'];
                if (! is_string($rawSubmittedAt) || trim($rawSubmittedAt) === '') {
                    throw ValidationException::withMessages([
                        'submitted_at' => 'Tanggal submit PM tidak boleh kosong bila dikirim.',
                    ]);
                }

                try {
                    $newSubmittedAt = Carbon::parse($rawSubmittedAt);
                } catch (\Throwable) {
                    throw ValidationException::withMessages([
                        'submitted_at' => 'Tanggal submit PM tidak valid.',
                    ]);
                }

                $oldSubmittedAt = $execution->submitted_at?->copy();
                // Form Review hanya mengirim presisi menit; pertahankan detik tersimpan bila menitnya sama.
                if (! $oldSubmittedAt || $oldSubmittedAt->format('Y-m-d H:i') !== $newSubmittedAt->format('Y-m-d H:i')) {
                    $changes[] = [
                        'field_name' => 'Tanggal Submit PM',
                        'old_value' => $oldSubmittedAt?->toDateTimeString(),
                        'new_value' => $newSubmittedAt->toDateTimeString(),
                        'change_note' => $changeNote,
                    ];
                    $execution->submitted_at = $newSubmittedAt;
                }
            }

            // Kunci map dari JSON/PHP harus berupa ID positif kanonik; string
            // seperti "12x" tidak boleh diam-diam menjadi item #12.
            $editedItems = [];
            foreach ((array) ($payload['items'] ?? []) as $rawItemId => $itemPayload) {
                $editedItems[$this->normalizeItemId($rawItemId, "items.{$rawItemId}")] = $itemPayload;
            }
            $contextualEntries = [];
            foreach ((array) ($payload['execution_contextual'] ?? []) as $rawItemId => $entry) {
                $contextualEntries[$this->normalizeItemId($rawItemId, "execution_contextual.{$rawItemId}")] = $entry;
            }
            $clearItemIds = [];
            foreach ((array) ($payload['execution_clear'] ?? []) as $rawItemId => $_) {
                $clearItemIds[$this->normalizeItemId($rawItemId, "execution_clear.{$rawItemId}")] = true;
            }
            $standardNotes = [];
            foreach ((array) ($payload['standard_notes'] ?? []) as $rawItemId => $note) {
                $standardNotes[$this->normalizeItemId($rawItemId, "standard_notes.{$rawItemId}")] = $note;
            }

            if ($execution->usesPartDocumentation() && $standardNotes !== []) {
                throw ValidationException::withMessages([
                    'standard_notes' => 'Catatan tersedia pada bagian mesin.',
                ]);
            }

            // Prevalidasi ownership/tipe seluruh payload di bawah lock canonical
            // sebelum satu pun item ditulis. Payload asing atau bentuk salah
            // tidak boleh menghasilkan partial update, revision, atau audit.
            foreach (array_keys($clearItemIds) as $itemId) {
                $item = $itemsById->get((int) $itemId);
                if (! $item) {
                    throw ValidationException::withMessages([
                        "execution_clear.{$itemId}" => 'Item eksekusi tidak ditemukan pada execution ini.',
                    ]);
                }
                if ($item->effectiveSelectionMode() !== 'multiple') {
                    throw ValidationException::withMessages([
                        "execution_clear.{$itemId}" => 'Clear hanya berlaku untuk hasil Action multiple legacy.',
                    ]);
                }
            }

            foreach ($editedItems as $itemId => $editedItem) {
                $item = $itemsById->get((int) $itemId);
                if (! $item) {
                    throw ValidationException::withMessages([
                        "items.{$itemId}" => 'Item eksekusi tidak ditemukan pada execution ini.',
                    ]);
                }
                if (! is_array($editedItem)) {
                    throw ValidationException::withMessages([
                        "items.{$itemId}" => 'Payload item eksekusi tidak valid.',
                    ]);
                }
                if ($item->isFrozenContextual()) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}" => 'Hasil Standard contextual tidak dapat dikoreksi melalui Review legacy.',
                    ]);
                }

                $unknownKeys = array_diff(array_keys($editedItem), ['action_value', 'number_value']);
                if ($unknownKeys !== []) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}" => 'Payload item mengandung field yang tidak diizinkan.',
                    ]);
                }

                $hasAction = array_key_exists('action_value', $editedItem);
                $hasNumber = array_key_exists('number_value', $editedItem);
                $actionValue = $hasAction ? $editedItem['action_value'] : null;
                $numberValue = $hasNumber ? $editedItem['number_value'] : null;
                if ($item->effectiveSelectionMode() === 'multiple') {
                    if ($hasAction && $actionValue !== null && ! is_array($actionValue)) {
                        throw ValidationException::withMessages([
                            "items.{$item->id}.action_value" => 'Koreksi hasil Action multiple harus berupa daftar pilihan.',
                        ]);
                    }
                } elseif ($hasAction && is_array($actionValue)) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}.action_value" => 'Nilai Action single tidak boleh berupa daftar.',
                    ]);
                }

                if ($item->input_type_snapshot === 'action' && $hasNumber && $numberValue !== null) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}.number_value" => 'Standard Action tidak menerima nilai number.',
                    ]);
                }
                if ($item->input_type_snapshot !== 'action' && $hasAction && $actionValue !== null) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}.action_value" => 'Standard number/range tidak menerima nilai Action.',
                    ]);
                }
            }

            foreach ($contextualEntries as $itemId => $entry) {
                $item = $itemsById->get((int) $itemId);
                if (! $item) {
                    throw ValidationException::withMessages([
                        "execution_contextual.{$itemId}" => 'Item eksekusi tidak ditemukan pada execution ini.',
                    ]);
                }
                if (! $item->isFrozenContextual()) {
                    throw ValidationException::withMessages([
                        "execution_contextual.{$itemId}" => 'Payload contextual hanya berlaku untuk item contextual yang dibekukan.',
                    ]);
                }
                if (! is_array($entry)) {
                    throw ValidationException::withMessages([
                        "execution_contextual.{$itemId}" => 'Payload contextual item tidak valid.',
                    ]);
                }
            }

            foreach ($standardNotes as $itemId => $note) {
                $item = $itemsById->get($itemId);
                if (! $item) {
                    throw ValidationException::withMessages([
                        "standard_notes.{$itemId}" => 'Item eksekusi tidak ditemukan pada execution ini.',
                    ]);
                }
                if (! $item->hasV2Definition()) {
                    throw ValidationException::withMessages([
                        "standard_notes.{$itemId}" => 'Catatan Standard hanya berlaku untuk item V2.',
                    ]);
                }
                if ($note !== null && ! is_string($note)) {
                    throw ValidationException::withMessages([
                        "standard_notes.{$itemId}" => 'Catatan Standard harus berupa teks.',
                    ]);
                }
            }

            // Writer contextual existing menangani validasi state, requiredness,
            // dan persistensi hasil Condition/Maintenance beku.
            foreach ($contextualEntries as $itemId => $entry) {
                $item = $itemsById->get($itemId);
                $result = $this->contextualResultService->apply(
                    $item,
                    $entry,
                    $actionResultsByItem->get($item->id, collect()),
                    true,
                    $changeNote,
                    false,
                    false,
                );
                if ($result['changed']) {
                    $changes = array_merge($changes, $result['changes']);
                }

                // Warning diturunkan dari semantic Action Condition beku yang
                // dipilih; tidak perlu memuat ulang baris hasil dari database.
                $semantic = null;
                if ($result['condition_action_id'] !== null) {
                    foreach ($item->frozenActions(PmAction::CATEGORY_CONDITION) as $conditionAction) {
                        if ((int) ($conditionAction['action_id'] ?? 0) === (int) $result['condition_action_id']) {
                            $semantic = $conditionAction['semantic_code'] ?? null;

                            break;
                        }
                    }
                }
                $warning = $this->warningService->evaluateCondition($semantic);
                $item->is_warning = $warning['is_warning'];
                $item->warning_message = $warning['warning_message'];
                if ($item->isDirty()) {
                    $item->save();
                }
            }

            foreach (array_keys($clearItemIds) as $itemId) {
                $item = $itemsById->get($itemId);
                if ($item->effectiveSelectionMode() === 'multiple' && ! array_key_exists($itemId, $editedItems)) {
                    $editedItems[$itemId] = ['action_value' => null];
                }
            }

            foreach ($editedItems as $itemId => $editedItem) {
                $editedItem = (array) $editedItem;
                $item = $itemsById->get((int) $itemId);
                if (! $item instanceof PmExecutionItem) {
                    throw ValidationException::withMessages([
                        "items.{$itemId}" => 'Item eksekusi tidak ditemukan pada execution ini.',
                    ]);
                }

                // Hasil multiple yang tidak dikoreksi tetap utuh. Scalar tetap bukan otoritas:
                // koreksi valid multiple hanya berupa daftar pilihan dari snapshot beku.
                if ($item->effectiveSelectionMode() === 'multiple') {
                    $submittedAction = $editedItem['action_value'] ?? null;
                    if ($submittedAction === null) {
                        if (! isset($clearItemIds[(int) $itemId])) {
                            continue;
                        }

                        $oldRows = $item->actionResults()->get();
                        $hasStoredResult = $oldRows->isNotEmpty()
                            || ($item->action_value !== null && $item->action_value !== '');
                        if ($hasStoredResult) {
                            $oldValue = $oldRows->isNotEmpty()
                                ? json_encode($oldRows->pluck('selected_label_snapshot')->all(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                                : (string) $item->action_value;
                            $changes[] = [
                                'field_name' => $this->historyService->formatHistoryFieldName('result', $item->pm_checksheet_part_id, $item->pm_checksheet_standard_id, $item->id, $item->part_name_snapshot, $item->standard_name_snapshot),
                                'old_value' => $oldValue,
                                'new_value' => null,
                                'change_note' => $changeNote,
                            ];

                            $item->actionResults()->delete();
                            if ($item->action_value !== null) {
                                $item->action_value = null;
                                $item->save();
                            }
                        }

                        continue;
                    }
                    if (! is_array($submittedAction)) {
                        throw ValidationException::withMessages([
                            "items.{$item->id}.action_value" => 'Koreksi hasil Action multiple belum tersedia.',
                        ]);
                    }

                    // Snapshot beku adalah sumber kebenaran koreksi; Master Action aktif tidak dikonsultasi.
                    $newRows = $this->actionService->resolveFrozenChoices(
                        $item->action_options_snapshot ?? [],
                        $submittedAction,
                        "items.{$item->id}.action_value",
                    );

                    // Representasi histori sama dengan Executor: JSON label beku agar koma di dalam label tidak ambigu.
                    $oldRows = $item->actionResults()->get();
                    $newValue = json_encode(array_column($newRows, 'selected_label_snapshot'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $oldValue = $oldRows->isNotEmpty()
                        ? json_encode($oldRows->pluck('selected_label_snapshot')->all(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                        : ($item->action_value !== null && $item->action_value !== '' ? (string) $item->action_value : null);
                    if ($oldValue !== $newValue) {
                        $changes[] = [
                            'field_name' => $this->historyService->formatHistoryFieldName('result', $item->pm_checksheet_part_id, $item->pm_checksheet_standard_id, $item->id, $item->part_name_snapshot, $item->standard_name_snapshot),
                            'old_value' => $oldValue,
                            'new_value' => $newValue,
                            'change_note' => $changeNote,
                        ];

                        // Baris child hasil ternormalisasi adalah otoritas tunggal multiple;
                        // scalar action_value lama dibersihkan agar tidak menjadi otoritas kedua.
                        $item->actionResults()->delete();
                        $item->actionResults()->createMany($newRows);
                        if ($item->action_value !== null) {
                            $item->action_value = null;
                            $item->save();
                        }
                    }

                    continue;
                }
                $oldState = $this->normalizedItemState($item);
                $isAction = $item->input_type_snapshot === 'action';
                if ($isAction) {
                    $newAction = strtoupper(trim((string) ($editedItem['action_value'] ?? '')));
                    $options = collect($item->action_options_snapshot ?? [])
                        ->map(fn ($option): string => strtoupper((string) $option))->all();
                    if ($newAction === '' || ! in_array($newAction, $options, true)) {
                        throw ValidationException::withMessages([
                            "items.{$item->id}.action_value" => 'Nilai action harus dipilih dari opsi yang tersedia.',
                        ]);
                    }
                    $item->action_value = $newAction;
                    $item->number_value = null;
                    $item->is_warning = false;
                    $item->warning_message = null;
                } else {
                    $numberValue = $this->warningService->normalizeMeasuredValue(
                        $editedItem['number_value'] ?? null,
                        "items.{$item->id}.number_value",
                    );
                    if ($numberValue === null) {
                        // Numeric V2 optional boleh dikosongkan; legacy dan
                        // required tetap mempertahankan aturan wajib isi.
                        if (! ($item->hasV2Definition() && ! $item->is_required_snapshot)) {
                            throw ValidationException::withMessages([
                                "items.{$item->id}.number_value" => 'Nilai number/range wajib diisi.',
                            ]);
                        }
                        $item->number_value = null;
                        $item->action_value = null;
                        $item->is_warning = false;
                        $item->warning_message = null;
                    } else {
                        $item->number_value = $numberValue;
                        $item->action_value = null;
                        $warning = $this->warningService->evaluate([
                            'input_type' => (string) $item->input_type_snapshot,
                            'target_value' => $item->target_value_snapshot,
                            'min_value' => $item->min_value_snapshot,
                            'max_value' => $item->max_value_snapshot,
                            'unit' => $item->unit_snapshot,
                        ], $numberValue);
                        $item->is_warning = $warning['is_warning'];
                        $item->warning_message = $warning['warning_message'];
                    }
                }

                $newState = $this->normalizedItemState($item);
                if ($oldState !== $newState) {
                    $changes[] = [
                        'field_name' => $this->historyService->formatHistoryFieldName('result', $item->pm_checksheet_part_id, $item->pm_checksheet_standard_id, $item->id, $item->part_name_snapshot, $item->standard_name_snapshot),
                        'old_value' => $this->itemDisplayValueFromState($oldState),
                        'new_value' => $this->itemDisplayValueFromState($newState),
                        'change_note' => $changeNote,
                    ];
                    $item->save();
                }
            }

            foreach ($standardNotes as $itemId => $note) {
                $item = $itemsById->get($itemId);
                if (! $item instanceof PmExecutionItem) {
                    throw ValidationException::withMessages([
                        "standard_notes.{$itemId}" => 'Item eksekusi tidak ditemukan pada execution ini.',
                    ]);
                }

                $newNote = $note === null ? null : trim((string) $note);
                $newNote = $newNote === '' ? null : $newNote;
                if ($item->standard_note !== $newNote) {
                    $changes[] = [
                        'field_name' => sprintf('Catatan Standard [I%d]', $item->id),
                        'old_value' => $item->standard_note,
                        'new_value' => $newNote,
                        'change_note' => $changeNote,
                    ];
                    $item->standard_note = $newNote;
                    $item->save();
                }
            }
            if ($execution->usesPartDocumentation()) {
                $canonicalPartNotes = (array) ($payload['part_notes'] ?? []);
                $changes = array_merge(
                    $changes,
                    $this->partNoteService->apply(
                        $execution,
                        $canonicalPartNotes,
                        $changeNote,
                    ),
                );
            } else {
                foreach ((array) ($payload['part_notes'] ?? []) as $partId => $note) {
                    $partItems = $itemsById->filter(fn (PmExecutionItem $item): bool => (int) $item->pm_checksheet_part_id === (int) $partId);
                    if ($partItems->isEmpty()) {
                        continue;
                    }
                    if ($partItems->contains(fn (PmExecutionItem $item): bool => $item->isFrozenContextual())) {
                        throw ValidationException::withMessages([
                            "part_notes.{$partId}" => 'Catatan bagian ini tidak dapat diubah.',
                        ]);
                    }
                    $newNote = trim((string) $note);
                    $newNote = $newNote === '' ? null : $newNote;
                    $firstPartItem = $partItems->first();
                    $oldNote = $firstPartItem->note !== null && trim((string) $firstPartItem->note) !== ''
                        ? trim((string) $firstPartItem->note)
                        : null;
                    if ($oldNote !== $newNote) {
                        $changes[] = [
                            'field_name' => 'Catatan Part: '.(string) $firstPartItem->part_name_snapshot,
                            'old_value' => $oldNote,
                            'new_value' => $newNote,
                            'change_note' => $changeNote,
                        ];
                        foreach ($partItems as $partItem) {
                            $partItem->note = $newNote;
                            $partItem->save();
                        }
                    }
                }
            }

            // review_note absen berarti tidak berubah; blank eksplisit
            // menghapus nilai lama dan tetap dicatat pada histori.
            if (array_key_exists('review_note', $payload)) {
                $rawReviewNote = $payload['review_note'];
                $reviewNote = $rawReviewNote === null ? null : trim((string) $rawReviewNote);
                $reviewNote = $reviewNote === '' ? null : $reviewNote;
                $oldReviewNote = $execution->review_note;
                if ($oldReviewNote !== $reviewNote) {
                    $changes[] = [
                        'field_name' => 'Review Note',
                        'old_value' => $oldReviewNote,
                        'new_value' => $reviewNote,
                        'change_note' => $changeNote,
                    ];
                    $execution->review_note = $reviewNote;
                }
            }

            if ($changes === []) {
                return;
            }

            $execution->revision = (int) $execution->revision + 1;
            $execution->save();
            $this->historyService->recordMany($execution, $admin, $changes);
            $this->activityLogService->log(
                request: $request,
                moduleName: 'pm_review',
                action: 'update',
                description: sprintf('Update PM execution #%d', $execution->id),
                tableName: 'pm_executions',
                recordId: $execution->id,
            );
        });
    }

    public function approve(Request $request, PmExecution $execution, ?User $admin, ?string $reviewNote, int $expectedRevision): void
    {
        DB::transaction(function () use ($request, $execution, $admin, $reviewNote, $expectedRevision): void {
            // Approval memakai urutan lock parent yang sama dengan lifecycle service untuk
            // mencegah deadlock dan memastikan occurrence tetap milik mesin yang benar.
            $machine = Machine::query()->whereKey($execution->machine_id)->lockForUpdate()->first();
            if (! $machine) {
                throw ValidationException::withMessages(['execution' => 'Mesin parent execution tidak ditemukan; approval dihentikan.']);
            }
            $scheduleDate = PmScheduleDate::query()->whereKey($execution->pm_schedule_date_id)->lockForUpdate()->first();
            if (! $scheduleDate || (int) $scheduleDate->machine_id !== (int) $machine->id) {
                throw ValidationException::withMessages(['execution' => 'Occurrence parent execution tidak ditemukan atau tidak sesuai mesin; approval dihentikan.']);
            }
            $lockedExecution = PmExecution::query()
                ->whereKey($execution->id)->where('pm_schedule_date_id', $scheduleDate->id)
                ->where('machine_id', $machine->id)->lockForUpdate()->first();
            if (! $lockedExecution) {
                throw ValidationException::withMessages(['execution' => 'Transaksi PM tidak ditemukan atau tidak sesuai dengan occurrence parent; approval dihentikan.']);
            }
            $this->assertExpectedRevision($lockedExecution, $expectedRevision);

            if ($lockedExecution->status !== 'waiting_review') {
                throw ValidationException::withMessages([
                    'execution' => sprintf('Hasil PM ini sudah berstatus %s.', $lockedExecution->status),
                ]);
            }
            $execution = $lockedExecution;

            // Nilai lama harus diambil sebelum save; setelah save original
            // Laravel sudah tersinkron dengan nilai baru sehingga audit
            // perubahan Review Note akan kehilangan nilai pembanding.
            $oldReviewNote = $execution->review_note;
            $submittedReviewNote = $reviewNote !== null ? trim($reviewNote) : null;
            $normalizedReviewNote = $reviewNote === null
                ? $oldReviewNote
                : ($submittedReviewNote === '' ? null : $submittedReviewNote);
            $approvalReason = $submittedReviewNote !== null && $submittedReviewNote !== ''
                ? $submittedReviewNote
                : 'Disetujui Admin.';

            $execution->forceFill([
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => $admin?->id,
                'approved_by_name_snapshot' => $admin?->name,
                'review_note' => $normalizedReviewNote,
                'revision' => (int) $execution->revision + 1,
            ])->save();
            $scheduleDate->forceFill([
                'status' => 'approved',
                'status_changed_at' => now(),
            ])->save();
            if ($admin) {
                if ($oldReviewNote !== $normalizedReviewNote) {
                    $this->historyService->record(
                        execution: $execution,
                        admin: $admin,
                        fieldName: 'Review Note',
                        oldValue: $oldReviewNote,
                        newValue: $normalizedReviewNote,
                        changeNote: $approvalReason,
                    );
                }
                $this->historyService->record(
                    execution: $execution, admin: $admin, fieldName: 'Status PM', oldValue: 'waiting_review',
                    newValue: 'approved', changeNote: $approvalReason,
                );
            }
            PrimeNotification::query()->where('notification_type', 'pm_waiting_review')
                ->where('related_table', 'pm_executions')->where('related_id', $execution->id)->delete();
            $this->activityLogService->log(
                request: $request, moduleName: 'pm_review', action: 'approve',
                description: sprintf('Approve PM execution #%d', $execution->id),
                tableName: 'pm_executions', recordId: $execution->id,
            );
        });
    }

    /**
     * Map JSON/PHP memakai kunci ID kanonik; alias seperti "12x" atau "012"
     * tidak boleh diam-diam menunjuk item lain.
     */
    private function normalizeItemId(mixed $rawKey, string $field): int
    {
        if (is_int($rawKey) && $rawKey > 0) {
            return $rawKey;
        }
        if (is_string($rawKey) && (int) $rawKey > 0 && (string) (int) $rawKey === $rawKey) {
            return (int) $rawKey;
        }

        throw ValidationException::withMessages([
            $field => 'ID item eksekusi tidak valid.',
        ]);
    }

    private function assertExpectedRevision(PmExecution $execution, int $expectedRevision): void
    {
        if ((int) $execution->revision !== $expectedRevision) {
            throw new StalePmExecutionException;
        }
    }

    /** @return array{action:?string,number:?string,warning:bool,warning_message:?string} */
    private function normalizedItemState(PmExecutionItem $item): array
    {
        return [
            'action' => $item->action_value !== null ? strtoupper(trim((string) $item->action_value)) : null,
            'number' => $item->number_value === null ? null : number_format((float) $item->number_value, 2, '.', ''),
            'warning' => (bool) $item->is_warning,
            'warning_message' => $item->warning_message !== null ? trim((string) $item->warning_message) : null,
        ];
    }

    /** @param array{action:?string,number:?string,warning:bool,warning_message:?string} $state */
    private function itemDisplayValueFromState(array $state): string
    {
        return $state['action'] ?? ($state['number'] !== null
            ? rtrim(rtrim($state['number'], '0'), '.')
            : '');
    }

    /**
     * Hapus PM execution melalui normal PM Review DELETE workflow.
     *
     * Mengembalikan array result dengan kunci 'allowed' dan 'message'.
     * Jika execution sudah memiliki status protected (in_progress, waiting_review, approved),
     * operasi ditolak tanpa mutation apapun untuk melindungi historical transaction.
     *
     * @return array{allowed:bool,message:string}
     */
    public function delete(Request $request, PmExecution $execution): array
    {
        return DB::transaction(function () use ($request, $execution): array {
            // Re-read execution with lock untuk mencegah race condition
            // antara pengecekan status dan mutation
            $lockedExecution = PmExecution::query()
                ->where('id', $execution->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedExecution) {
                return [
                    'allowed' => false,
                    'message' => 'Transaksi PM tidak ditemukan.',
                ];
            }

            // Protected status check DI DALAM transaksi dengan lock
            if (! $this->canDelete($lockedExecution)) {
                return [
                    'allowed' => false,
                    'message' => 'Transaksi PM yang sudah dimulai tidak dapat dihapus karena merupakan data pekerjaan/histori.',
                ];
            }

            $scheduleDate = $lockedExecution->scheduleDate;

            $this->activityLogService->log(
                request: $request,
                moduleName: 'pm_review',
                action: 'delete',
                description: sprintf('Delete PM execution #%d', $lockedExecution->id),
                tableName: 'pm_executions',
                recordId: $lockedExecution->id,
                oldValues: [
                    'status' => $lockedExecution->status,
                    'machine_id' => $lockedExecution->machine_id,
                    'operator_name_snapshot' => $lockedExecution->operator_name_snapshot,
                ],
            );

            $mediaList = PmExecutionMedia::query()->where('pm_execution_id', $lockedExecution->id)->get();
            foreach ($mediaList as $media) {
                // File dapat berada di disk publik (historis) atau privat (baru);
                // hapus dari disk yang benar-benar menyimpan path tersebut.
                foreach (array_filter([$media->file_path, $media->original_file_path]) as $path) {
                    Storage::disk(PmExecutionMediaService::diskForPath((string) $path))->delete($path);
                }
            }

            $lockedExecution->forceDelete();

            if ($scheduleDate) {
                $scheduleDate->forceFill([
                    'status' => 'scheduled',
                    'status_changed_at' => now(),
                ])->save();
            }

            PrimeNotification::query()
                ->where('related_table', 'pm_executions')
                ->where('related_id', $lockedExecution->id)
                ->delete();

            return [
                'allowed' => true,
                'message' => 'Hasil PM berhasil dihapus permanen.',
            ];
        });
    }

    protected function itemDisplayValue(PmExecutionItem $item): string
    {
        if ($item->input_type_snapshot === 'action') {
            return (string) ($item->action_value ?? '');
        }

        return $item->number_value !== null
            ? rtrim(rtrim((string) number_format((float) $item->number_value, 2, '.', ''), '0'), '.')
            : '';
    }
}
