<?php

namespace App\Services\Master;

use App\Http\Requests\Master\UpdatePmChecksheetVueCandidateRequest;
use App\Models\Machine;
use App\Models\PmAction;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmChecksheetPart;
use App\Models\PmChecksheetStandard;
use App\Models\PmSchedule;
use App\Services\Auth\ActivityLogService;
use App\Services\PM\BusinessDate;
use App\Services\PM\LifecyclePolicy;
use App\Services\PM\PlanningPeriodPolicy;
use App\Services\PM\PmScheduleDateReconciler;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PmChecksheetService
{
    public function __construct(
        protected ActivityLogService $activityLog,
        protected PmScheduleDateReconciler $scheduleDateReconciler,
        protected PlanningPeriodPolicy $planningPeriodPolicy,
        protected PmActionService $actionService,
        protected LifecyclePolicy $lifecyclePolicy,
    ) {}

    public function create(Request $request, array $payload): PmChecksheet
    {
        return DB::transaction(function () use ($request, $payload): PmChecksheet {
            // Status awal ditulis setelah seluruh Machine terkait dikunci
            // ascending. Materialisasi occurrence memakai Machine sebagai
            // boundary serialisasi, sehingga status baru tidak pernah terlihat
            // sebelum lock Machine dilepas.
            $lockedMachines = $this->lockMachinesAscending($payload['selected_machine_ids'] ?? []);

            $checksheet = PmChecksheet::query()->create([
                'checksheet_code' => $payload['checksheet_code'],
                'checksheet_name' => $payload['checksheet_name'],
                'description' => $payload['description'] ?? null,
                'is_active' => (bool) ($payload['is_active'] ?? true),
                'created_by' => $request->user()?->id,
                'assignment_history_known' => true,
            ]);

            // Baris Checksheet baru belum terlihat transaksi lain sehingga tidak
            // perlu dikunci; lock Checksheet setelah Machine terkunci dilarang.
            $this->syncWizardData($checksheet, $payload, $request, [], $lockedMachines);

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_checksheet',
                action: 'create',
                description: sprintf('Create checksheet %s', $checksheet->checksheet_code),
                tableName: 'pm_checksheets',
                recordId: $checksheet->id,
                newValues: $checksheet->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']),
            );

            return $checksheet->fresh(['machineAssignments.parts.standards', 'machineAssignments.schedules.scheduleDates']);
        });
    }

    public function update(
        Request $request,
        PmChecksheet $checksheet,
        array $payload,
        array $scheduleAlreadyAppliedMachineIds = [],
    ): PmChecksheet {
        return DB::transaction(function () use ($request, $checksheet, $payload, $scheduleAlreadyAppliedMachineIds): PmChecksheet {
            $checksheet = PmChecksheet::query()->whereKey($checksheet->id)->lockForUpdate()->firstOrFail();
            $oldValues = $checksheet->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']);
            $this->assertStandardIdentities($checksheet, $payload);
            $this->assertLegacyUpdateProtectsContextualStandards($request, $checksheet, $payload);

            // Writer status wajib mengunci seluruh Machine terkait ascending
            // sebelum mengubah is_active. Gabungan assignment existing, mesin
            // terpilih, dan skip list Apply memastikan boundary serialisasi
            // materialisasi occurrence mencakup mesin yang tidak ikut diubah.
            $lockedMachines = $this->lockMachinesAscending(array_merge(
                PmChecksheetMachine::query()
                    ->where('pm_checksheet_id', $checksheet->id)
                    ->orderBy('machine_id')
                    ->pluck('machine_id')
                    ->all(),
                (array) ($payload['selected_machine_ids'] ?? []),
                $scheduleAlreadyAppliedMachineIds,
            ));

            $checksheet->fill([
                'checksheet_code' => $payload['checksheet_code'],
                'checksheet_name' => $payload['checksheet_name'],
                'description' => $payload['description'] ?? null,
                'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : (bool) $checksheet->is_active,
            ])->save();

            // Status hasil simpan sudah otoritatif; sync memakai instance
            // terkunci ini agar reconcile membaca status tujuan, bukan snapshot
            // lama.
            $this->syncWizardData($checksheet, $payload, $request, $scheduleAlreadyAppliedMachineIds, $lockedMachines);

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_checksheet',
                action: 'update',
                description: sprintf('Update checksheet %s', $checksheet->checksheet_code),
                tableName: 'pm_checksheets',
                recordId: $checksheet->id,
                oldValues: $oldValues,
                newValues: $checksheet->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']),
            );

            return $checksheet->fresh(['machineAssignments.parts.standards', 'machineAssignments.schedules.scheduleDates']);
        });
    }

    public function deactivate(Request $request, PmChecksheet $checksheet): void
    {
        DB::transaction(function () use ($request, $checksheet): void {
            $checksheet = PmChecksheet::query()->whereKey($checksheet->id)->lockForUpdate()->firstOrFail();
            $oldValues = $checksheet->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']);

            // Kunci seluruh Machine assignment ascending sebelum menulis status.
            $this->lockMachinesAscending(PmChecksheetMachine::query()
                ->where('pm_checksheet_id', $checksheet->id)
                ->pluck('machine_id')
                ->all());

            $checksheet->forceFill(['is_active' => false])->save();

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_checksheet',
                action: 'deactivate',
                description: sprintf('Deactivate checksheet %s', $checksheet->checksheet_code),
                tableName: 'pm_checksheets',
                recordId: $checksheet->id,
                oldValues: $oldValues,
                newValues: $checksheet->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']),
            );
        });
    }

    public function activate(Request $request, PmChecksheet $checksheet): void
    {
        DB::transaction(function () use ($request, $checksheet): void {
            $checksheet = PmChecksheet::query()->whereKey($checksheet->id)->lockForUpdate()->firstOrFail();
            $oldValues = $checksheet->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']);

            // Kunci seluruh Machine assignment ascending sebelum menulis status.
            $this->lockMachinesAscending(PmChecksheetMachine::query()
                ->where('pm_checksheet_id', $checksheet->id)
                ->pluck('machine_id')
                ->all());

            $checksheet->forceFill(['is_active' => true])->save();

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_checksheet',
                action: 'activate',
                description: sprintf('Activate checksheet %s', $checksheet->checksheet_code),
                tableName: 'pm_checksheets',
                recordId: $checksheet->id,
                oldValues: $oldValues,
                newValues: $checksheet->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']),
            );
        });
    }

    public function delete(Request $request, PmChecksheet $checksheet): void
    {
        DB::transaction(function () use ($request, $checksheet): void {
            // Re-read dan kunci baris di bawah transaksi agar keputusan eligibility
            // tidak berkompetisi dengan operasi assignment concurrent.
            $locked = PmChecksheet::withTrashed()
                ->whereKey($checksheet->id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldValues = $locked->only(['checksheet_code', 'checksheet_name', 'description', 'is_active']);
            $checksheetId = $locked->id;
            $checksheetCode = $locked->checksheet_code;

            // Guard 1: masih memiliki assignment aktif saat ini.
            if ($locked->machineAssignments()->exists()) {
                throw new DomainException(
                    'PM Checksheet yang sudah terhubung ke mesin tidak dapat dihapus. '
                    .'Nonaktifkan checksheet jika tidak lagi digunakan.'
                );
            }

            // Guard 2: legacy row — riwayat assignment tidak dapat dipastikan.
            if (! $locked->assignment_history_known) {
                throw new DomainException(
                    'Data operasional lama tidak dapat dihapus permanen karena riwayat penggunaannya '
                    .'tidak dapat dipastikan. Nonaktifkan checksheet jika tidak lagi digunakan.'
                );
            }

            // Guard 3: pernah memiliki assignment (marker terisi) — histori mungkin ada.
            if ($locked->first_observed_machine_assignment_at !== null) {
                throw new DomainException(
                    'PM Checksheet yang sudah terhubung ke mesin tidak dapat dihapus. '
                    .'Nonaktifkan checksheet jika tidak lagi digunakan.'
                );
            }

            // Kondisi lolos: history_known=true, belum pernah punya assignment, tidak ada assignment kini.
            $locked->forceDelete();

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_checksheet',
                action: 'delete',
                description: sprintf('Delete checksheet %s', $checksheetCode),
                tableName: 'pm_checksheets',
                recordId: $checksheetId,
                oldValues: $oldValues,
            );
        });
    }

    /**
     * @return array{selected: int, schedules: list<array{schedule: PmSchedule, result: array{examined: int, created: int, restored: int, removed: int, unchanged: int, conflicts: int}}>, totals: array{examined: int, created: int, restored: int, removed: int, unchanged: int, conflicts: int}, has_conflicts: bool, has_changes: bool}
     */
    public function previewScheduleDates(PmChecksheet $checksheet): array
    {
        return $this->aggregateSchedulePreviews($this->activeSchedulesFor($checksheet->id)->get());
    }

    /**
     * @return array{selected: int, schedules: list<array{schedule: PmSchedule, result: array{examined: int, created: int, restored: int, removed: int, unchanged: int, conflicts: int}}>, totals: array{examined: int, created: int, restored: int, removed: int, unchanged: int, conflicts: int}, has_conflicts: bool, has_changes: bool}
     */
    public function reconcileScheduleDates(Request $request, PmChecksheet $checksheet): array
    {
        return DB::transaction(function () use ($request, $checksheet): array {
            $lockedChecksheet = PmChecksheet::query()
                ->lockForUpdate()
                ->findOrFail($checksheet->id);

            if (! $lockedChecksheet->is_active) {
                throw new DomainException('Checksheet nonaktif tidak dapat disinkronkan.');
            }

            // TASK-003 Slice 3: Ambil ID mesin yang memiliki jadwal aktif saja
            // (bukan semua assignment) untuk menghindari lock berlebihan
            $machineIds = PmChecksheetMachine::query()
                ->where('pm_checksheet_id', $lockedChecksheet->id)
                ->whereHas('schedules', fn ($q) => $q->active())
                ->orderBy('machine_id', 'asc')
                ->pluck('machine_id')
                ->unique()
                ->values()
                ->all();

            // TASK-003 Slice 3: Kunci mesin berurutan ascending SEBELUM jadwal
            if (! empty($machineIds)) {
                Machine::query()
                    ->whereIn('id', $machineIds)
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();
            }

            // NOW lock schedules (after machines are locked)
            $schedules = $this->activeSchedulesFor($lockedChecksheet->id)
                ->lockForUpdate()
                ->get();

            if ($schedules->isEmpty()) {
                throw new DomainException('Tidak ada jadwal PM aktif untuk disinkronkan.');
            }

            $preview = $this->aggregateSchedulePreviews($schedules);

            // Cek unresolved schedule sebelum has_conflicts/has_changes
            if ($preview['unresolved'] ?? false) {
                throw new DomainException('Tanggal mulai PM belum ditentukan. Atur tanggal mulai PM pada pengaturan jadwal.');
            }

            if ($preview['has_conflicts']) {
                throw new DomainException('Sinkronisasi dibatalkan karena terdapat konflik pada tanggal yang sudah terlindungi.');
            }

            if (! $preview['has_changes']) {
                throw new DomainException('Tidak ada perubahan jadwal yang dapat diterapkan.');
            }

            $actualTotals = [
                'examined' => 0,
                'created' => 0,
                'restored' => 0,
                'removed' => 0,
                'unchanged' => 0,
                'conflicts' => 0,
            ];

            foreach ($schedules as $schedule) {
                $result = $this->scheduleDateReconciler->reconcile($schedule);

                foreach ($actualTotals as $counter => $total) {
                    $actualTotals[$counter] = $total + $result[$counter];
                }
            }

            if ($actualTotals['conflicts'] > 0) {
                throw new DomainException('Sinkronisasi dibatalkan karena terjadi konflik saat penerapan perubahan.');
            }

            $this->activityLog->log(
                request: $request,
                moduleName: 'master_checksheet',
                action: 'reconcile_schedule_dates',
                description: sprintf('Reconcile schedule dates for checksheet %s', $lockedChecksheet->checksheet_code),
                tableName: 'pm_checksheets',
                recordId: $lockedChecksheet->id,
                newValues: [
                    'selected' => $preview['selected'],
                    ...$actualTotals,
                ],
            );

            return [
                ...$preview,
                'totals' => $actualTotals,
                'has_conflicts' => false,
                'has_changes' => $actualTotals['created'] + $actualTotals['restored'] + $actualTotals['removed'] > 0,
            ];
        });
    }

    /**
     * Memastikan identitas Standard payload unik dan hanya menunjuk Standard
     * milik Checksheet ini sebelum data apa pun diubah.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertStandardIdentities(PmChecksheet $checksheet, array $payload): void
    {
        $standardIds = [];
        foreach ($payload['standards'] as $rows) {
            foreach ($rows as $row) {
                if (! array_key_exists('id', $row)) {
                    continue;
                }

                $id = filter_var($row['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || in_array($id, $standardIds, true)) {
                    throw ValidationException::withMessages([
                        'wizard_payload.standards' => 'ID standard tidak valid atau duplikat dalam payload checksheet.',
                    ]);
                }
                $standardIds[] = $id;
            }
        }

        if ($standardIds === []) {
            return;
        }

        $ownedIds = DB::table('pm_checksheet_standards as standard')
            ->join('pm_checksheet_parts as part', 'part.id', '=', 'standard.pm_checksheet_part_id')
            ->join('pm_checksheet_machines as machine', 'machine.id', '=', 'part.pm_checksheet_machine_id')
            ->where('machine.pm_checksheet_id', $checksheet->id)
            ->whereIn('standard.id', $standardIds)
            ->orderBy('standard.id')
            ->lockForUpdate()
            ->pluck('standard.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (count($ownedIds) !== count($standardIds)) {
            throw ValidationException::withMessages([
                'wizard_payload.standards' => 'Standard yang diedit bukan milik Checksheet ini.',
            ]);
        }
    }

    /**
     * Wizard lama tidak memiliki kontrak ID/membership contextual. Lindungi
     * seluruh Standard contextual tersimpan dari update lewat jalur tersebut.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertLegacyUpdateProtectsContextualStandards(Request $request, PmChecksheet $checksheet, array $payload): void
    {
        if ($request instanceof UpdatePmChecksheetVueCandidateRequest) {
            return;
        }

        $hasContextualStandards = PmChecksheetStandard::query()
            ->where('selection_mode', 'contextual')
            ->whereHas('part.checksheetMachine', fn (Builder $query) => $query
                ->where('pm_checksheet_id', $checksheet->id)
                ->whereIn('machine_id', $payload['selected_machine_ids']))
            ->exists();

        if ($hasContextualStandards) {
            throw ValidationException::withMessages([
                'wizard_payload.standards' => 'Checksheet dengan Standard contextual hanya dapat diperbarui melalui kandidat Vue.',
            ]);
        }
    }

    public function toWizardPayload(PmChecksheet $checksheet): array
    {
        $selectedMachineIds = [];
        $parts = [];
        $standards = [];
        $schedule = null;

        foreach ($checksheet->machineAssignments as $assignment) {
            $machineId = (int) $assignment->machine_id;
            $selectedMachineIds[] = $machineId;
            $parts[$machineId] = [];

            foreach ($assignment->parts as $part) {
                $partId = (string) $part->id;
                $parts[$machineId][] = [
                    'id' => $partId,
                    'name' => $part->part_name,
                    'description' => $part->description,
                ];

                $standards[$partId] = $part->standards->map(function (PmChecksheetStandard $standard): array {
                    $payload = [
                        ...($standard->selection_mode === 'contextual' ? ['id' => (int) $standard->id] : []),
                        'name' => $standard->standard_name,
                        'input_type' => $standard->input_type,
                        'selection_mode' => $standard->selection_mode,
                        'action_options' => $standard->action_options ?? [],
                        'target_value' => $standard->target_value,
                        'min_value' => $standard->min_value,
                        'max_value' => $standard->max_value,
                        'unit' => $standard->unit,
                        'description' => $standard->description,
                        'is_required' => (bool) $standard->is_required,
                        'is_active' => (bool) $standard->is_active,
                    ];
                    if ($standard->selection_mode === 'contextual') {
                        return [...$payload, 'action_members' => $standard->actions->map(fn (PmAction $action): array => [
                            'id' => (int) $action->id,
                            'semantic_code' => $action->pivot->semantic_code,
                        ])->all()];
                    }

                    $actionIds = $standard->actions->pluck('id')->map(fn ($actionId) => (int) $actionId)->values()->all();

                    return $actionIds === [] ? $payload : [...$payload, 'action_ids' => $actionIds];
                })->all();
            }

            // Integritas era current diperiksa independen untuk SETIAP assignment,
            // bukan hanya assignment pertama yang mengisi payload bersama. Sibling
            // berikutnya yang invalid tidak boleh terlewat hanya karena payload
            // Schedule sudah terisi oleh assignment sebelumnya.
            $currentSchedules = $assignment->schedules
                ->whereIn('lifecycle_status', ['active', 'paused'])
                ->values();
            if ($currentSchedules->count() > 1) {
                throw new DomainException('Integrity current schedule era ganda terdeteksi.');
            }

            if ($schedule === null) {
                // Payload wizard hanya boleh menampilkan konfigurasi current era.
                $assignmentSchedule = $currentSchedules->first();

                if ($assignmentSchedule !== null) {
                    $schedule = [
                        'frequency_type' => $assignmentSchedule->frequency_type,
                        'weekly_days' => $assignmentSchedule->weekly_days ?? [],
                        'monthly_day' => $assignmentSchedule->monthly_day,
                        'operational_from' => optional($assignmentSchedule->operational_from)->toDateString(),
                        'start_date' => optional($assignmentSchedule->start_date)->toDateString(),
                        'generate_until' => optional($assignmentSchedule->generate_until)->toDateString(),
                    ];
                }
            }
        }

        return [
            'selected_machine_ids' => $selectedMachineIds,
            'parts' => $parts,
            // Checksheet tanpa part menghasilkan $standards = [] (array PHP kosong).
            // json_encode mengubah array kosong menjadi "[]", bukan "{}", sehingga
            // JS menerima Array alih-alih Object dan kehilangan assignment key dinamis.
            // Cast ke stdClass hanya saat kosong agar array berisi entry tetap dikodekan
            // sebagai object JSON dengan key string — array PHP berisi entry sudah aman.
            'standards' => $standards === [] ? new \stdClass : $standards,
            'schedule' => $schedule,
        ];
    }

    protected function syncWizardData(
        PmChecksheet $checksheet,
        array $payload,
        Request $request,
        array $scheduleAlreadyAppliedMachineIds,
        EloquentCollection $lockedMachines,
    ): void {
        // Pemanggil wajib sudah mengunci Checksheet (atau baru membuatnya) lalu
        // seluruh Machine terkait ascending sebelum memanggil method ini.
        // Jangan mengambil lock Checksheet lagi setelah Machine terkunci.
        $lockedChecksheet = $checksheet;

        // Normalisasi ID terpilih; Machine yang tidak terpilih tetap sudah
        // dikunci oleh pemanggil sebagai assignment existing.
        $selectedMachineIds = $this->normalizeMachineIds($payload['selected_machine_ids']);

        $parts = $payload['parts'];
        $standards = $payload['standards'];
        $schedule = $payload['schedule'];

        $dormantAssignments = [];
        foreach ($selectedMachineIds as $machineId) {
            $assignment = PmChecksheetMachine::query()->firstOrCreate(
                [
                    'pm_checksheet_id' => $checksheet->id,
                    'machine_id' => $machineId,
                ],
                [
                    'assigned_at' => now(),
                    'created_by' => $request->user()?->id,
                ],
            );

            // Stamp marker pertama kali saat assignment baru benar-benar dibuat,
            // berlaku untuk semua checksheet — termasuk legacy (assignment_history_known=false).
            // Gunakan nilai dari instance terkunci agar tidak bergantung state in-memory.
            // Legacy row tetap dilindungi Guard 2 dari deletion meski marker sudah terisi.
            if ($assignment->wasRecentlyCreated
                && $lockedChecksheet->first_observed_machine_assignment_at === null
            ) {
                $lockedChecksheet->forceFill(['first_observed_machine_assignment_at' => now()])->save();
                // Perbarui juga instance yang beredar agar iterasi berikutnya tidak double-stamp.
                $checksheet->first_observed_machine_assignment_at = $lockedChecksheet->first_observed_machine_assignment_at;
            }

            foreach (($parts[$machineId] ?? []) as $partRow) {
                $part = PmChecksheetPart::query()->updateOrCreate(
                    [
                        'pm_checksheet_machine_id' => $assignment->id,
                        'part_name' => $partRow['name'],
                    ],
                    [
                        'description' => $partRow['description'] ?? null,
                        'is_active' => true,
                    ],
                );

                $partKey = (string) ($partRow['id'] ?? '');

                foreach (($standards[$partKey] ?? []) as $standardRow) {
                    if (isset($standardRow['id']) && ! filter_var($standardRow['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                        throw ValidationException::withMessages([
                            'wizard_payload.standards' => 'ID standard tidak valid dalam payload checksheet.',
                        ]);
                    }

                    $standardAttributes = [
                        'input_type' => $standardRow['input_type'],
                        'target_value' => $standardRow['input_type'] === 'number' ? $standardRow['target_value'] : null,
                        'min_value' => $standardRow['input_type'] === 'range' ? $standardRow['min_value'] : null,
                        'max_value' => $standardRow['input_type'] === 'range' ? $standardRow['max_value'] : null,
                        'unit' => $standardRow['unit'] ?? null,
                        'description' => $standardRow['description'] ?? null,
                        'is_required' => (bool) ($standardRow['is_required'] ?? true),
                        'is_active' => (bool) ($standardRow['is_active'] ?? true),
                    ];

                    // Wizard lama tidak mengirim mode; update tersebut tidak boleh
                    // mengubah definisi Action yang telah tersimpan.
                    if ($standardRow['input_type'] !== 'action') {
                        $standardAttributes['selection_mode'] = null;
                    } elseif (array_key_exists('selection_mode', $standardRow)) {
                        $standardAttributes['selection_mode'] = $standardRow['selection_mode'];
                    }

                    // Payload contextual hanya sah dengan anggota Condition eksplisit
                    // dan tanpa format membership legacy.
                    $selectionMode = $standardAttributes['selection_mode'] ?? null;
                    if ((array_key_exists('action_members', $standardRow) !== ($selectionMode === 'contextual'))
                        || ($selectionMode === 'contextual'
                            && (array_key_exists('action_ids', $standardRow) || array_key_exists('action_options', $standardRow)))
                    ) {
                        throw ValidationException::withMessages([
                            'wizard_payload.standards' => 'Standard contextual wajib memakai action_members tanpa format membership legacy.',
                        ]);
                    }

                    // Payload dengan action_ids hanya menyinkronkan pivot; kolom
                    // legacy action_options tidak boleh ditulis ulang/dinormalisasi.
                    if ($selectionMode !== 'contextual'
                        && ($standardRow['input_type'] !== 'action' || ! array_key_exists('action_ids', $standardRow))
                    ) {
                        $standardAttributes['action_options'] = $standardRow['input_type'] === 'action'
                            ? array_values($standardRow['action_options'] ?? [])
                            : null;
                    }

                    $standard = null;
                    if (isset($standardRow['id'])) {
                        $standard = PmChecksheetStandard::query()
                            ->whereKey($standardRow['id'])
                            ->where('pm_checksheet_part_id', $part->id)
                            ->lockForUpdate()
                            ->first();
                        if ($standard === null) {
                            throw ValidationException::withMessages([
                                'wizard_payload.standards' => 'Standard yang diedit tidak ditemukan pada part terkait.',
                            ]);
                        }
                    }
                    // Standard baru dicocokkan dengan nama (kontrak wizard lama),
                    // sedangkan Standard contextual yang diedit dikenali oleh ID
                    // agar rename tidak membuat identitas baru. ID juga dipakai
                    // untuk menolak nama yang sudah dipakai Standard lain.
                    $standard ??= PmChecksheetStandard::query()
                        ->where('pm_checksheet_part_id', $part->id)
                        ->where('standard_name', $standardRow['name'])
                        ->lockForUpdate()
                        ->first();
                    // State tersimpan diperiksa sebelum mutasi: format legacy tidak
                    // boleh menurunkan atau menghapus Standard contextual beserta
                    // semantik membership-nya.
                    if ($standard?->selection_mode === 'contextual' && $selectionMode !== 'contextual') {
                        throw ValidationException::withMessages([
                            'wizard_payload.standards' => 'Standard contextual tersimpan hanya dapat diubah melalui format contextual.',
                        ]);
                    }

                    // Standard tersimpan tetap dapat dirawat ketika rollout V2 dihentikan.
                    if ($selectionMode === 'contextual'
                        && (! config('pm.executor_v2_enabled', false) || ! config('pm.review_v2_enabled', false))
                        && (! isset($standardRow['id']) || $standard?->selection_mode !== 'contextual')
                    ) {
                        throw ValidationException::withMessages([
                            'wizard_payload.standards' => 'Standard contextual baru memerlukan PM Executor V2 dan Review V2.',
                        ]);
                    }

                    if ($standard === null) {
                        $standard = PmChecksheetStandard::query()->create([
                            'pm_checksheet_part_id' => $part->id,
                            'standard_name' => $standardRow['name'],
                            ...$standardAttributes,
                        ]);
                    } else {
                        $standard->fill(['standard_name' => $standardRow['name'], ...$standardAttributes])->save();
                    }

                    if ($standardRow['input_type'] === 'action' && array_key_exists('action_members', $standardRow)) {
                        $members = $standardRow['action_members'];
                        $orderedActionIds = array_map('intval', array_column($members, 'id'));
                        $lockOrderIds = $orderedActionIds;
                        sort($lockOrderIds, SORT_NUMERIC);
                        $lockedById = PmAction::query()->whereIn('id', $lockOrderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                        if ($lockedById->count() !== count($lockOrderIds)
                            || $lockedById->contains(fn (PmAction $action): bool => ! in_array($action->category, [PmAction::CATEGORY_CONDITION, PmAction::CATEGORY_MAINTENANCE], true))
                        ) {
                            throw ValidationException::withMessages([
                                'wizard_payload.standards' => 'Pilih Master Action Condition atau Maintenance yang sudah terklasifikasi.',
                            ]);
                        }

                        $persistedSemantics = DB::table('pm_checksheet_standard_actions')
                            ->where('pm_checksheet_standard_id', $standard->id)
                            ->pluck('semantic_code', 'pm_action_id')
                            ->all();
                        $hasCondition = false;
                        $activeConditionCodes = [];
                        $activeMemberCount = 0;
                        foreach ($members as $member) {
                            $actionId = (int) $member['id'];
                            $action = $lockedById->get($actionId);
                            if ($action->category === PmAction::CATEGORY_CONDITION) {
                                $hasCondition = true;
                                if (! in_array($member['semantic_code'], ['ok', 'ng'], true)) {
                                    throw ValidationException::withMessages([
                                        'wizard_payload.standards' => 'Setiap anggota Condition wajib memiliki penilaian OK atau NG.',
                                    ]);
                                }
                                if ($action->is_active) {
                                    $activeConditionCodes[] = $member['semantic_code'];
                                }
                            } elseif ($member['semantic_code'] !== null) {
                                throw ValidationException::withMessages([
                                    'wizard_payload.standards' => 'Anggota Maintenance tidak boleh memiliki penilaian Condition.',
                                ]);
                            }

                            // Anggota nonaktif hanya boleh dipertahankan sebagai relasi
                            // yang sama dengan penilaian tersimpan yang tidak berubah.
                            if (! $action->is_active
                                && (! array_key_exists($actionId, $persistedSemantics)
                                    || $persistedSemantics[$actionId] !== $member['semantic_code'])
                            ) {
                                throw ValidationException::withMessages([
                                    'wizard_payload.standards' => 'Action nonaktif hanya dapat dipertahankan tanpa mengubah penilaian.',
                                ]);
                            }
                            if ($action->is_active) {
                                $activeMemberCount++;
                            }
                        }

                        if ($activeMemberCount === 0) {
                            throw ValidationException::withMessages([
                                'wizard_payload.standards' => 'Standard contextual wajib memiliki minimal satu Master Action aktif.',
                            ]);
                        }

                        // Maintenance-only tidak memerlukan Condition; jika Condition
                        // ada, kelengkapan OK/NG dihitung dari Action yang masih aktif.
                        if ($hasCondition
                            && (! in_array('ok', $activeConditionCodes, true) || ! in_array('ng', $activeConditionCodes, true))
                        ) {
                            throw ValidationException::withMessages([
                                'wizard_payload.standards' => 'Condition wajib memiliki minimal satu penilaian OK dan satu NG pada Action aktif.',
                            ]);
                        }

                        DB::table('pm_checksheet_standard_actions')->where('pm_checksheet_standard_id', $standard->id)->delete();
                        $now = now();
                        DB::table('pm_checksheet_standard_actions')->insert(array_map(
                            fn (array $member, int $index): array => [
                                'pm_checksheet_standard_id' => $standard->id,
                                'pm_action_id' => (int) $member['id'],
                                'position' => $index + 1,
                                'semantic_code' => $member['semantic_code'],
                                'created_at' => $now,
                                'updated_at' => $now,
                            ],
                            $members,
                            array_keys($members),
                        ));
                    } elseif ($standardRow['input_type'] === 'action' && array_key_exists('action_ids', $standardRow)) {
                        // Membership lama tetap disinkronkan melalui kontrak V1.
                        $orderedActionIds = array_values(array_unique(array_map('intval', (array) $standardRow['action_ids'])));

                        if ($orderedActionIds === []) {
                            throw ValidationException::withMessages([
                                'wizard_payload.standards' => 'Standard action wajib memilih minimal 1 Master Action.',
                            ]);
                        }

                        PmChecksheetStandard::query()->whereKey($standard->id)->lockForUpdate()->firstOrFail();
                        $existingActionIds = DB::table('pm_checksheet_standard_actions')->where('pm_checksheet_standard_id', $standard->id)->pluck('pm_action_id')->map(fn ($actionId): int => (int) $actionId)->all();
                        $lockOrderIds = $orderedActionIds;
                        sort($lockOrderIds, SORT_NUMERIC);
                        $lockedById = PmAction::query()->whereIn('id', $lockOrderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                        if ($lockedById->count() !== count($lockOrderIds)
                            || $lockedById->contains(fn (PmAction $action): bool => ! $action->is_active && ! in_array($action->id, $existingActionIds, true))
                        ) {
                            throw ValidationException::withMessages(['wizard_payload.standards' => 'Master Action terpilih tidak valid atau sudah nonaktif.']);
                        }
                        if (! $lockedById->contains(fn (PmAction $action): bool => $action->is_active)) {
                            throw ValidationException::withMessages(['wizard_payload.standards' => 'Standard action wajib memiliki minimal 1 Master Action aktif.']);
                        }
                        $actionRows = collect($orderedActionIds)->values()->map(fn (int $actionId, int $position): array => [
                            'pm_checksheet_standard_id' => $standard->id,
                            'pm_action_id' => $actionId,
                            'position' => $position + 1,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ])->all();
                        DB::table('pm_checksheet_standard_actions')->where('pm_checksheet_standard_id', $standard->id)->delete();
                        DB::table('pm_checksheet_standard_actions')->insert($actionRows);
                    }

                    // Standard yang bukan lagi tipe Action tidak memiliki pilihan
                    // Action; pivot lama dibersihkan. Snapshot historis tetap aman
                    // karena tersimpan terpisah di pm_execution_items.
                    if ($standardRow['input_type'] !== 'action') {
                        $standard->actions()->detach();
                    }

                    // Pivot menang atas legacy; hanya Action aktif yang akan dibekukan saat Start.
                    if ($standard->effectiveSelectionMode() === 'multiple') {
                        $mappedActions = $standard->actions()->reorder('pm_actions.id')
                            ->lockForUpdate()->get(['pm_actions.action_label', 'pm_actions.is_active']);
                        $offeredLabels = $mappedActions->isNotEmpty()
                            ? $mappedActions->filter(fn (PmAction $action): bool => (bool) $action->is_active)
                                ->pluck('action_label')->all()
                            : ($standard->action_options ?? []);

                        if ($offeredLabels === []) {
                            throw ValidationException::withMessages([
                                'wizard_payload.standards' => 'Mode Pilih Banyak memerlukan minimal satu pilihan Action aktif.',
                            ]);
                        }

                        if (! $this->actionService->hasUniqueLabelIdentities($offeredLabels)) {
                            throw ValidationException::withMessages([
                                'wizard_payload.standards' => 'Mode Pilih Banyak memerlukan pilihan Action dengan label unik.',
                            ]);
                        }
                    }
                }
            }

            if (in_array($machineId, $scheduleAlreadyAppliedMachineIds, true)) {
                continue;
            }
            // Era current selalu dipilih dari state non-terminal; first() lintas
            // histori dilarang karena ENDED tidak pernah boleh menjadi konfigurasi live.
            $currentSchedules = PmSchedule::query()
                ->where('pm_checksheet_machine_id', $assignment->id)
                ->currentEra()
                ->orderBy('id')
                ->get();
            if ($currentSchedules->count() > 1) {
                throw ValidationException::withMessages([
                    'schedule' => 'Integrity current schedule era ganda terdeteksi.',
                ]);
            }
            $existingSchedule = $currentSchedules->first();

            // Histori ENDED tetap menjadi bukti dormant meskipun row soft-deleted;
            // query eksplisit withTrashed() mencegah save biasa membuat era baru.
            $hasEndedHistory = PmSchedule::query()
                ->withTrashed()
                ->where('pm_checksheet_machine_id', $assignment->id)
                ->where('lifecycle_status', 'ended')
                ->exists();
            if ($existingSchedule === null && $hasEndedHistory) {
                // Assignment dormant tidak gagal seluruh save; hasilnya di-flash
                // terstruktur agar admin tahu recommission explicit diperlukan.
                $dormantAssignments[] = [
                    'assignment_id' => $assignment->id,
                    'status' => 'dormant_skipped',
                    'reason' => 'Schedule era sebelumnya sudah berstatus ended.',
                    'instruction' => 'Gunakan recommission explicit untuk membuat era operasional baru.',
                ];

                continue;
            }

            if ($existingSchedule === null && $lockedMachines->get($machineId)?->lifecycle_status !== 'active') {
                throw ValidationException::withMessages([
                    'schedule' => 'Era schedule baru hanya dapat dibuat untuk Machine aktif.',
                ]);
            }

            $window = $this->resolveScheduleWindow($existingSchedule, $schedule);
            $scheduleAttributes = [
                'frequency_type' => $schedule['frequency_type'],
                'weekly_days' => $schedule['frequency_type'] === 'weekly' ? array_values($schedule['weekly_days']) : null,
                'monthly_day' => $schedule['frequency_type'] === 'monthly' ? $schedule['monthly_day'] : null,
                'operational_from' => $window['operational_from'],
                'start_date' => $window['start_date'],
                'generate_until' => $window['generate_until'],
                'created_by' => $request->user()?->id,
            ];

            if ($existingSchedule === null || $existingSchedule->lifecycle_status === 'active') {
                $scheduleAttributes = [
                    ...$scheduleAttributes,
                    ...$this->lifecyclePolicy->scheduleProjection(true),
                ];
            }

            // Hanya current era yang di-update; era ENDED tidak pernah menjadi target upsert.
            $scheduleModel = $existingSchedule ?? PmSchedule::query()->create([
                'pm_checksheet_machine_id' => $assignment->id,
                ...$scheduleAttributes,
            ]);
            if ($existingSchedule !== null) {
                $scheduleModel->fill($scheduleAttributes)->save();
            }

            if ($existingSchedule === null || $existingSchedule->lifecycle_status === 'active') {
                $this->scheduleDateReconciler->reconcile($scheduleModel);
            }
        }
        if ($dormantAssignments !== []) {
            $request->session()->flash('dormant_assignments', $dormantAssignments);
        }
    }

    /**
     * Hitung jendela operasional untuk satu jadwal.
     *
     * @param  array<string, mixed>  $schedule
     * @return array{operational_from: string|null, start_date: string|null, generate_until: string|null}
     */
    protected function resolveScheduleWindow(?PmSchedule $existingSchedule, array $schedule): array
    {
        $operationalFrom = $schedule['operational_from'] ?? null;

        if (! empty($operationalFrom)) {
            $operationalFromDate = Carbon::parse($operationalFrom)->startOfDay();
            $businessToday = BusinessDate::today();

            // planning_start = max(business_today, operational_from);
            // planning_end   = planning_start + initialMonths (no-overflow);
            // generate_until = planning_end (inklusif), dihitung backend-side.
            $window = $this->planningPeriodPolicy->planningWindow($businessToday, $operationalFromDate);

            // start_date (batas operasional) HARUS sama dengan operational_from,
            // bukan planning_start. planning_start = max(business_today,
            // operational_from) hanya menjadi batas bawah GENERATION (mengisi
            // generate_until), bukan nilai yang dipersist pada start_date.
            // Dengan ini, pada jalur update dengan operational_from di masa lalu,
            // start_date tetap mengikuti operational_from (kontrak TASK-002).
            return [
                'operational_from' => $operationalFromDate->toDateString(),
                'start_date' => $operationalFromDate->toDateString(),
                'generate_until' => $window['planning_end']->toDateString(),
            ];
        }

        // Jalur legacy: pertahankan nilai jadwal lama, atau fallback ke kunci
        // legacy payload saat membuat jadwal baru (kompatibilitas defensif).
        return [
            'operational_from' => $existingSchedule?->operational_from?->toDateString(),
            'start_date' => $existingSchedule?->start_date?->toDateString() ?? $schedule['start_date'] ?? null,
            'generate_until' => $existingSchedule?->generate_until?->toDateString() ?? $schedule['generate_until'] ?? null,
        ];
    }

    /**
     * @param  array<int, int|string>  $machineIds
     * @return array<int, int>
     */
    private function normalizeMachineIds(array $machineIds): array
    {
        $normalized = [];
        foreach ($machineIds as $machineId) {
            $id = (int) $machineId;
            $normalized[$id] = $id;
        }

        $normalized = array_values($normalized);
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    /**
     * Kunci Machine dalam urutan ID ascending agar writer status dan
     * materialisasi occurrence memakai boundary serialisasi yang sama tanpa
     * memegang ID tinggi sebelum ID rendah.
     *
     * @param  array<int, int|string>  $machineIds
     * @return EloquentCollection<int, Machine>
     */
    private function lockMachinesAscending(array $machineIds): EloquentCollection
    {
        $ids = $this->normalizeMachineIds($machineIds);
        if ($ids === []) {
            return new EloquentCollection;
        }

        return Machine::query()
            ->whereIn('id', $ids)
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /** @return Builder<PmSchedule> */
    private function activeSchedulesFor(int $checksheetId): Builder
    {
        return PmSchedule::query()
            ->active()
            ->whereHas('checksheetMachine', fn (Builder $query) => $query->where('pm_checksheet_id', $checksheetId))
            ->with('checksheetMachine.machine')
            ->orderBy('id');
    }

    /**
     * @param  iterable<PmSchedule>  $schedules
     * @return array{selected: int, schedules: list<array{schedule: PmSchedule, result: array{examined: int, created: int, restored: int, removed: int, unchanged: int, conflicts: int}}>, totals: array{examined: int, created: int, restored: int, removed: int, unchanged: int, conflicts: int}, has_conflicts: bool, has_changes: bool}
     */
    private function aggregateSchedulePreviews(iterable $schedules): array
    {
        $totals = [
            'examined' => 0,
            'created' => 0,
            'restored' => 0,
            'removed' => 0,
            'unchanged' => 0,
            'conflicts' => 0,
        ];
        $rows = [];
        $hasUnresolved = false;

        foreach ($schedules as $schedule) {
            $result = $this->scheduleDateReconciler->preview($schedule);
            $hasUnresolved = $hasUnresolved
                || $schedule->operational_from === null
                || ($result['unresolved'] ?? false);

            foreach ($totals as $counter => $total) {

                $totals[$counter] = $total + $result[$counter];
            }

            $rows[] = [
                'schedule' => $schedule,
                'result' => $result,
            ];
        }

        $result = [
            'selected' => count($rows),
            'schedules' => $rows,
            'totals' => $totals,
            'has_conflicts' => $totals['conflicts'] > 0,
            'has_changes' => $totals['created'] + $totals['restored'] + $totals['removed'] > 0,
        ];

        return $hasUnresolved ? [...$result, 'unresolved' => true] : $result;
    }
}
