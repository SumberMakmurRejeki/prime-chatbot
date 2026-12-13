<?php

namespace App\Services\Master;

use App\Models\Machine;
use App\Models\PmChecksheet;
use App\Models\PmChecksheetMachine;
use App\Models\PmSchedule;
use App\Services\PM\BusinessDate;
use App\Services\PM\LifecyclePolicy;
use App\Services\PM\PlanningPeriodPolicy;
use App\Services\PM\PmScheduleDateReconciler;
use App\Services\PM\StalePreviewException;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Layanan preview dan apply untuk update jadwal PM checksheet.
 *
 * Preview: membaca state saat ini, menghitung desired dates dari payload,
 * mengklasifikasi perbedaan, menghasilkan fingerprint, tanpa menulis DB.
 *
 * Apply: lock baris, verifikasi fingerprint cocok, persist config baru,
 * reconcile dates, kembalikan token baru.
 */
class PmScheduleUpdateService
{
    public function __construct(
        protected PmScheduleDateReconciler $reconciler,
        protected PlanningPeriodPolicy $planningPeriodPolicy,
        protected LifecyclePolicy $lifecyclePolicy,
    ) {}

    /**
     * Preview dampak perubahan jadwal tanpa menulis ke database.
     *
     * @param  array<string, mixed>  $schedulePayload  Payload schedule dari wizard.
     * @return array{status: string, impact: array<string, list<string>>, counts: array<string, int>, unresolved: bool, has_conflicts: bool, has_changes: bool, token: string, dormant_assignments: list<array<string, mixed>>, business_today: string}
     */
    public function preview(
        PmChecksheet $checksheet,
        array $schedulePayload,
        ?array $candidateMachineIds = null,
        ?bool $targetActive = null,
    ): array {
        // Impact dan token membaca snapshot yang sama agar Apply tidak
        // menerima dampak yang berbeda dari hasil yang ditinjau.
        return DB::transaction(fn (): array => $this->previewSnapshot(
            PmChecksheet::query()->findOrFail($checksheet->id),
            $schedulePayload,
            $candidateMachineIds,
            $targetActive,
        ));
    }

    private function previewSnapshot(PmChecksheet $checksheet, array $schedulePayload, ?array $candidateMachineIds, ?bool $targetActive): array
    {
        $candidateMachineIds = $this->normalizeCandidateMachineIds($candidateMachineIds);
        $businessToday = BusinessDate::today();
        $targetActive ??= (bool) $checksheet->is_active;
        $impact = array_fill_keys(['created', 'restored', 'removed', 'retained', 'protected', 'conflict'], []);

        $this->assertSingleCurrentEra($checksheet);

        // Payload atau schedule tersimpan NULL sama-sama unresolved.
        // Current era saja menjadi sumber state; dormant assignment tidak dianggap unresolved.
        $hasUnresolvedSchedule = PmSchedule::query()
            ->currentEra()
            ->whereHas('checksheetMachine', fn ($query) => $query->where('pm_checksheet_id', $checksheet->id))
            ->whereNull('operational_from')
            ->exists();

        if (empty($schedulePayload['operational_from'] ?? null) || $hasUnresolvedSchedule) {
            return [
                'status' => 'unresolved',
                'unresolved' => true,
                'has_changes' => false,
                'has_conflicts' => false,
                'impact' => $impact,
                'counts' => array_map('count', $impact),
                'token' => '',
                'dormant_assignments' => [],
                'candidate_assignments' => [],
                // Kontrak response preview selalu menyertakan business_today,
                // termasuk jalur unresolved, agar bentuk response konsisten.
                'business_today' => $businessToday->toDateString(),
            ];

        }

        $attributes = $this->scheduleAttributes($schedulePayload, $businessToday);
        $assignments = PmChecksheetMachine::query()
            ->where('pm_checksheet_id', $checksheet->id)
            ->with(['machine', 'schedules' => fn ($query) => $query->currentEra()])
            ->withExists(['schedules as has_ended_history' => fn ($query) => $query->withTrashed()->where('lifecycle_status', 'ended')])
            ->orderBy('machine_id')
            ->get();
        $candidateMachines = $candidateMachineIds === null
            ? collect()
            : Machine::query()
                ->whereIn('id', $candidateMachineIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $dormantAssignments = [];

        foreach ($assignments as $assignment) {
            $schedule = $assignment->schedules->first();
            if ($schedule === null && $assignment->has_ended_history) {
                $dormantAssignments[] = $this->dormantAssignment($assignment);

                continue;
            }

            if ($assignment->machine !== null) {
                $this->mergeImpact($impact, $schedule ?? new PmSchedule(['lifecycle_status' => 'active']), $attributes, $targetActive, $assignment->machine);
            }
        }

        $candidateAssignments = [];
        if ($candidateMachineIds !== null) {
            $assignedMachineIds = $assignments->pluck('machine_id')
                ->map(fn ($machineId): int => (int) $machineId)
                ->all();

            foreach (array_diff($candidateMachineIds, $assignedMachineIds) as $machineId) {
                $machine = $candidateMachines->get($machineId);
                $this->assertNewMachineIsEligible($machine);

                $candidateAssignments[] = [
                    'machine_id' => (int) $machine->id,
                    'machine_code' => $machine->machine_code,
                    'machine_name' => $machine->machine_name,
                ];

                $this->mergeImpact($impact, new PmSchedule(['lifecycle_status' => 'active']), $attributes, $targetActive, $machine);
            }
        }
        $hasConflicts = $impact['conflict'] !== [];
        $hasChanges = $impact['created'] !== [] || $impact['restored'] !== [] || $impact['removed'] !== [] || $candidateAssignments !== [];

        // Frontend lama memakai `created` sebagai daftar tanggal yang kembali tersedia.
        $impact['created'] = [...$impact['created'], ...$impact['restored']];
        foreach ($impact as &$dates) {
            sort($dates);
        }
        unset($dates);

        // Tentukan status: conflict > normal > zero.
        if ($hasConflicts) {
            $status = 'conflict';
        } elseif ($hasChanges) {
            $status = 'normal';
        } else {
            $status = 'zero';
        }

        return [
            'status' => $status,
            'impact' => $impact,
            'counts' => array_map('count', $impact),
            // Konflik integritas occurrence bukan unresolved (operational_from NULL).
            'unresolved' => false,
            'has_conflicts' => $hasConflicts,
            'has_changes' => $hasChanges,
            'token' => $this->fingerprint($checksheet, $businessToday, $schedulePayload, $candidateMachineIds, $candidateMachines, $targetActive),
            'dormant_assignments' => $dormantAssignments,
            'candidate_assignments' => $candidateAssignments,
            'business_today' => $businessToday->toDateString(),
        ];
    }

    /** @param array<string, list<string>> $impact */
    private function mergeImpact(array &$impact, PmSchedule $schedule, array $attributes, bool $targetActive, Machine $machine): void
    {
        $plan = $this->reconciler->plan($schedule, $attributes, $targetActive, $machine, false);
        foreach ($plan['result']['impact'] as $key => $dates) {
            array_push($impact[$key], ...$dates);
        }
    }

    private function assertNewMachineIsEligible(?Machine $machine): void
    {
        if ($machine === null || ! $machine->is_active || ! $this->lifecyclePolicy->isLive('machine', (string) $machine->lifecycle_status)) {
            throw ValidationException::withMessages([
                'wizard_payload.selected_machine_ids' => 'Mesin baru harus aktif untuk menerapkan jadwal.',
            ]);
        }
    }

    /**
     * Hitung fingerprint deterministik atas state tersimpan dan payload preview.
     */
    public function fingerprint(
        PmChecksheet $checksheet,
        Carbon $businessToday,
        array $schedulePayload = [],
        ?array $candidateMachineIds = null,
        ?Collection $machineSnapshots = null,
        ?bool $targetActive = null,
        bool $lockScheduleState = false,
        ?Collection $endedAssignmentIds = null,
    ): string {
        $candidateMachineIds = $this->normalizeCandidateMachineIds($candidateMachineIds);
        $data = [
            'business_today' => $businessToday->toDateString(),
            'checksheet_id' => $checksheet->id,
            'persisted_active' => (bool) $checksheet->is_active,
            'target_active' => $targetActive ?? (bool) $checksheet->is_active,
            'schedule_payload' => $schedulePayload,
            'machines' => [],
        ];
        if ($candidateMachineIds !== null) {
            $candidateMachines = $machineSnapshots ?? Machine::query()
                ->whereIn('id', $candidateMachineIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');
            $data['candidate_machine_ids'] = $candidateMachineIds;
            $data['candidate_machines'] = [];

            foreach ($candidateMachineIds as $machineId) {
                $machine = $candidateMachines->get($machineId);
                $data['candidate_machines'][] = [
                    'machine_id' => $machineId,
                    'exists' => $machine !== null,
                    'is_active' => $machine?->is_active,
                    'lifecycle_status' => $machine?->lifecycle_status,
                    'effective_live_from' => $machine?->effective_live_from?->toDateString(),
                ];
            }
        }

        $assignments = PmChecksheetMachine::query()
            ->where('pm_checksheet_id', $checksheet->id)
            ->with([
                'machine',
                // Fingerprint occurrence hanya membaca era current; status
                // dormant diikat terpisah tanpa menyertakan detail historis.
                'schedules' => function ($query) use ($lockScheduleState): void {
                    $query->currentEra()->orderBy('id')->with([
                        'scheduleDates' => function ($dateQuery) use ($lockScheduleState): void {
                            $dateQuery->withTrashed()->orderBy('scheduled_date')->with([
                                'executions' => fn ($q) => $q->withTrashed()->orderBy('id')
                                    ->when($lockScheduleState, fn ($q) => $q->lockForUpdate()),
                            ])->when($lockScheduleState, fn ($q) => $q->lockForUpdate());
                        },
                    ])->when($lockScheduleState, fn ($q) => $q->lockForUpdate());
                },
            ])
            ->when($endedAssignmentIds === null, fn ($query) => $query->withExists([
                'schedules as has_ended_history' => fn ($schedule) => $schedule->withTrashed()->where('lifecycle_status', 'ended'),
            ]))
            ->orderBy('machine_id')
            ->get();

        foreach ($assignments as $assignment) {
            $machine = $machineSnapshots?->get((int) $assignment->machine_id) ?? $assignment->machine;
            $machineData = [
                'machine_id' => $assignment->machine_id,
                'lifecycle_status' => $machine?->lifecycle_status,
                'effective_live_from' => $machine?->effective_live_from?->toDateString(),
                'dormant' => $assignment->schedules->isEmpty() && ($endedAssignmentIds !== null
                    ? $endedAssignmentIds->has($assignment->id)
                    : (bool) $assignment->has_ended_history),
                'schedules' => [],
            ];

            foreach ($assignment->schedules as $schedule) {
                $scheduleData = [
                    'id' => $schedule->id,
                    'machine_id' => $assignment->machine_id,
                    'lifecycle_status' => $schedule->lifecycle_status,
                    'effective_live_from' => $schedule->effective_live_from?->toDateString(),
                    'frequency_type' => $schedule->frequency_type,
                    'weekly_days' => $schedule->weekly_days,
                    'monthly_day' => $schedule->monthly_day,
                    'operational_from' => $schedule->operational_from?->toDateString(),
                    'start_date' => $schedule->start_date?->toDateString(),
                    'generate_until' => $schedule->generate_until?->toDateString(),
                    'is_active' => $schedule->is_active,
                    'dates' => [],
                ];

                foreach ($schedule->scheduleDates as $dateRow) {
                    // Bangun data tanggal beserta execution-nya untuk fingerprint.
                    $dateData = [
                        'id' => $dateRow->id,
                        'scheduled_date' => $dateRow->scheduled_date->toDateString(),
                        'status' => $dateRow->status,
                        'deleted_at' => $dateRow->deleted_at?->toDateTimeString(),
                        'executions' => [],
                    ];

                    foreach ($dateRow->executions as $execution) {
                        $dateData['executions'][] = [
                            'id' => $execution->id,
                            'status' => $execution->status,
                            'deleted_at' => $execution->deleted_at?->toDateTimeString(),
                        ];
                    }

                    // Append dateData ke scheduleData setelah semua execution diproses.
                    $scheduleData['dates'][] = $dateData;
                }

                // Append scheduleData ke machineData setelah semua dates diproses.
                $machineData['schedules'][] = $scheduleData;
            }

            // Append machineData ke data setelah semua schedules diproses.
            $data['machines'][] = $machineData;
        }

        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', $json, config('app.key'));
    }

    /**
     * @param  array<int, int|string>|null  $machineIds
     * @return list<int>|null
     */
    private function normalizeCandidateMachineIds(?array $machineIds): ?array
    {
        if ($machineIds === null) {
            return null;
        }

        $normalizedIds = array_values(array_unique(array_map(
            static fn (int|string $machineId): int => (int) $machineId,
            $machineIds,
        )));
        sort($normalizedIds, SORT_NUMERIC);

        return $normalizedIds;
    }

    /**
     * Pastikan paling banyak satu era current per assignment pada checksheet.
     *
     * Dua era non-terminal untuk assignment yang sama melanggar invariant
     * TASK-006/ADR-010. Fail closed (bukan memilih era secara implisit) agar
     * tidak ada mutasi yang dilakukan pada state yang ambigu.
     *
     * @throws ValidationException Ketika ditemukan era current ganda.
     */
    private function assertSingleCurrentEra(PmChecksheet $checksheet): void
    {
        // Duplikat era diperiksa per assignment; soft-deleted tidak dihitung.
        $duplicates = PmSchedule::query()
            ->currentEra()
            ->whereHas(
                'checksheetMachine',
                fn ($query) => $query->where('pm_checksheet_id', $checksheet->id)
            )
            ->select('pm_checksheet_machine_id')
            ->selectRaw('COUNT(*) AS era_count')
            ->groupBy('pm_checksheet_machine_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('pm_checksheet_machine_id');

        if ($duplicates->isNotEmpty()) {
            throw ValidationException::withMessages([
                'schedule' => 'Integritas era Schedule ganda terdeteksi; update dibatalkan tanpa mutasi apapun.',
            ]);
        }
    }

    /**
     * Evaluasi seluruh keputusan occurrence pada konfigurasi tujuan sebelum
     * persist. Dipanggil setelah lock Checksheet, Machine, dan Schedule.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Collection<int, PmSchedule>  $schedules
     * @param  Collection<int, Machine>  $machineSnapshots
     * @return list<array{schedule: PmSchedule, machine: Machine, plan: array<string, mixed>}>
     *
     * @throws ValidationException
     */
    private function planOccurrenceChanges(
        array $attributes,
        Collection $schedules,
        Collection $machineSnapshots,
        bool $checksheetActive,
    ): array {
        $plans = [];

        foreach ($schedules as $schedule) {
            // PAUSED dipertahankan apa adanya: edit konfigurasi tidak boleh
            // memicu materialisasi atau resume implisit.
            if ($schedule->lifecycle_status !== 'active') {
                continue;
            }

            $machine = $machineSnapshots->get((int) $schedule->checksheetMachine?->machine_id);
            if ($machine === null) {
                throw ValidationException::withMessages([
                    'schedule' => 'Mesin jadwal PM tidak ditemukan; perubahan tidak dapat diterapkan.',
                ]);
            }

            $plan = $this->reconciler->plan($schedule, $attributes, $checksheetActive, $machine, true);
            $this->reconciler->assertApplicable($plan['result']);
            $plans[] = ['schedule' => $schedule, 'machine' => $machine, 'plan' => $plan];
        }

        return $plans;
    }

    /**
     * Terapkan perubahan jadwal dengan proteksi transaksi dan locking.
     *
     * @param  array<string, mixed>  $schedulePayload  Payload schedule dari wizard.
     * @param  (Closure(PmChecksheet): void)|null  $persistMaster  Simpan master dan assignment tanpa rekonsiliasi.
     * @return array{status: string, counts: array<string, int>, has_conflicts: bool, has_changes: bool, token: string}
     *
     * @throws StalePreviewException Jika fingerprint tidak cocok (state berubah).
     */
    public function apply(
        PmChecksheet $checksheet,
        array $schedulePayload,
        string $token,
        ?array $candidateMachineIds = null,
        ?bool $targetActive = null,
        ?Closure $persistMaster = null,
    ): array {
        $candidateMachineIds = $this->normalizeCandidateMachineIds($candidateMachineIds);
        // Tolak apply unresolved sebelum lock, token, transaksi, atau mutasi apa pun.
        if (empty($schedulePayload['operational_from'] ?? null)) {
            return [
                'status' => 'unresolved',
                'message' => 'Tanggal awal operasional wajib diisi sebelum menerapkan jadwal.',
            ];
        }

        return DB::transaction(function () use ($checksheet, $schedulePayload, $token, $candidateMachineIds, $targetActive, $persistMaster): array {
            // Tangkap tanggal bisnis di dalam transaksi agar konsisten dengan lock.
            $businessToday = BusinessDate::today();
            // Lock baris checksheet untuk mencegah perubahan konkuren.
            $lockedChecksheet = PmChecksheet::query()
                ->lockForUpdate()
                ->findOrFail($checksheet->id);
            $targetActive ??= (bool) $lockedChecksheet->is_active;

            // TASK-003 Slice 3: lock every persisted assignment Machine plus any
            // newly selected candidate Machine before locking schedules.
            $existingMachineIds = PmChecksheetMachine::query()
                ->where('pm_checksheet_id', $lockedChecksheet->id)
                ->orderBy('machine_id', 'asc')
                ->pluck('machine_id')
                ->map(fn ($machineId): int => (int) $machineId)
                ->all();
            $machineIds = array_values(array_unique([
                ...$existingMachineIds,
                ...($candidateMachineIds ?? []),
            ]));
            sort($machineIds, SORT_NUMERIC);
            $machineSnapshots = collect();
            if ($machineIds !== []) {
                $machineSnapshots = Machine::query()
                    ->whereIn('id', $machineIds)
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
            }

            // Baca era current dan penanda ended setelah Machine terkunci.
            // Era ended tidak ditulis dan tidak boleh diganti dengan era baru.
            $eras = PmSchedule::withTrashed()
                ->where(fn ($query) => $query->where('lifecycle_status', 'ended')
                    ->orWhere(fn ($query) => $query->whereNull('deleted_at')->currentEra()))
                ->whereHas(
                    'checksheetMachine',
                    fn ($query) => $query->where('pm_checksheet_id', $lockedChecksheet->id)
                )
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();
            $lockedSchedules = $eras->whereIn('lifecycle_status', ['active', 'paused']);
            $endedAssignmentIds = $eras->where('lifecycle_status', 'ended')->pluck('pm_checksheet_machine_id')->flip();

            // Schedule legacy tetap unresolved meskipun payload membawa tanggal valid.
            if ($lockedSchedules->contains(fn (PmSchedule $schedule): bool => $schedule->operational_from === null)) {
                return [
                    'status' => 'unresolved',
                    'message' => 'Jadwal tersimpan tanpa tanggal awal operasional belum dapat diterapkan.',
                ];
            }

            $currentFingerprint = $this->fingerprint(
                $lockedChecksheet,
                $businessToday,
                $schedulePayload,
                $candidateMachineIds,
                $machineSnapshots,
                $targetActive,
                lockScheduleState: true,
                endedAssignmentIds: $endedAssignmentIds,
            );

            // Verifikasi token cocok. Jika tidak, state berubah antara preview
            // dan apply -> lempar StalePreviewException.
            if (! hash_equals($token, $currentFingerprint)) {
                throw new StalePreviewException;
            }

            if ($lockedSchedules->groupBy('pm_checksheet_machine_id')->contains(fn (Collection $eras): bool => $eras->count() > 1)) {
                throw ValidationException::withMessages([
                    'schedule' => 'Integritas era Schedule ganda terdeteksi; update dibatalkan tanpa mutasi apapun.',
                ]);
            }
            if ($candidateMachineIds !== null) {
                if (array_diff($existingMachineIds, $candidateMachineIds) !== []) {
                    throw ValidationException::withMessages([
                        'selected_machine_ids' => 'Mesin yang sudah ditetapkan tidak dapat dihapus dari checksheet.',
                    ]);
                }
                foreach (array_diff($candidateMachineIds, $existingMachineIds) as $machineId) {
                    $this->assertNewMachineIsEligible($machineSnapshots->get($machineId));
                }
            }

            $attributes = $this->scheduleAttributes($schedulePayload, $businessToday);
            $plans = $this->planOccurrenceChanges($attributes, $lockedSchedules, $machineSnapshots, $targetActive);
            $persistMaster?->__invoke($lockedChecksheet);
            [$newSchedules, $dormantAssignments] = $this->persistScheduleConfig($lockedChecksheet, $attributes, $lockedSchedules, $machineSnapshots, $endedAssignmentIds);
            $plans = [...$plans, ...$this->planOccurrenceChanges($attributes, $newSchedules, $machineSnapshots, $targetActive)];

            $totalCounts = array_fill_keys(['examined', 'created', 'restored', 'removed', 'protected', 'unchanged', 'conflicts'], 0);
            foreach ($plans as $entry) {
                $this->reconciler->applyPlan($entry['schedule'], $entry['machine'], $entry['plan']);
                foreach ($totalCounts as $key => $count) {
                    $totalCounts[$key] = $count + $entry['plan']['result'][$key];
                }
            }

            // Hitung ulang fingerprint baru setelah mutasi.
            $freshToken = $this->fingerprint(
                $lockedChecksheet->fresh(),
                $businessToday,
                $schedulePayload,
                $candidateMachineIds,
                $machineSnapshots,
                $targetActive,
                lockScheduleState: true,
                endedAssignmentIds: $endedAssignmentIds,
            );

            return [
                'status' => 'applied',
                'counts' => $totalCounts,
                'has_conflicts' => $totalCounts['conflicts'] > 0,
                'has_changes' => $totalCounts['created'] + $totalCounts['restored'] + $totalCounts['removed'] > 0,
                'token' => $freshToken,
                'dormant_assignments' => $dormantAssignments,
            ];
        });
    }

    /** @param array<string, mixed> $payload */
    private function scheduleAttributes(array $payload, Carbon $businessToday): array
    {
        $operationalFrom = Carbon::parse($payload['operational_from'])->startOfDay();
        $window = $this->planningPeriodPolicy->planningWindow($businessToday, $operationalFrom);

        return [
            'frequency_type' => $payload['frequency_type'],
            'weekly_days' => $payload['frequency_type'] === 'weekly' ? array_values($payload['weekly_days'] ?? []) : null,
            'monthly_day' => $payload['frequency_type'] === 'monthly' ? $payload['monthly_day'] : null,
            'operational_from' => $operationalFrom->toDateString(),
            'start_date' => $operationalFrom->toDateString(),
            'generate_until' => $window['planning_end']->toDateString(),
        ];
    }

    /**
     * Simpan konfigurasi setelah plan Schedule existing lolos validasi.
     * Era ended tidak boleh diganti; hanya Schedule baru yang perlu plan kedua.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Collection<int, PmSchedule>  $lockedSchedules
     * @param  Collection<int, Machine>  $machineSnapshots
     * @param  Collection<int, int>  $endedAssignmentIds  ID assignment sebagai key.
     * @return array{Collection<int, PmSchedule>, list<array<string, mixed>>}
     */
    private function persistScheduleConfig(
        PmChecksheet $checksheet,
        array $attributes,
        Collection $lockedSchedules,
        Collection $machineSnapshots,
        Collection $endedAssignmentIds,
    ): array {
        $byAssignment = $lockedSchedules->keyBy('pm_checksheet_machine_id');
        $assignments = $checksheet->machineAssignments()
            ->orderBy('machine_id')
            ->get();
        $newSchedules = collect();
        $dormant = [];

        foreach ($assignments as $assignment) {
            $schedule = $byAssignment->get($assignment->id);
            if ($schedule !== null) {
                $schedule->fill($attributes)->save();

                continue;
            }

            if ($endedAssignmentIds->has($assignment->id)) {
                $dormant[] = $this->dormantAssignment($assignment);

                continue;
            }

            $machine = $machineSnapshots->get((int) $assignment->machine_id);
            if ($machine === null || ! $this->lifecyclePolicy->isLive('machine', (string) $machine->lifecycle_status)) {
                continue;
            }
            $schedule = $assignment->schedules()->create([
                ...$attributes,
                ...$this->lifecyclePolicy->scheduleProjection(true),
                'created_by' => $assignment->created_by,
            ]);
            $schedule->setRelation('checksheetMachine', $assignment);
            $newSchedules->push($schedule);
        }

        return [$newSchedules, $dormant];
    }

    private function dormantAssignment(PmChecksheetMachine $assignment): array
    {
        return [
            'assignment_id' => $assignment->id,
            'status' => 'dormant_skipped',
            'reason' => 'Assignment hanya memiliki era Schedule berstatus ended.',
            'instruction' => 'Era operasional baru hanya dapat dibuat melalui recommission yang eksplisit.',
        ];
    }
}
