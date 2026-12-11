<?php

namespace App\Services\PM;

use App\Models\Machine;
use App\Models\PmExecution;
use App\Models\PmSchedule;
use App\Models\PmScheduleDate;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PmScheduleDateReconciler
{
    public function __construct(
        private readonly LifecyclePolicy $lifecyclePolicy,
    ) {}

    /**
     * @return array{examined: int, created: int, restored: int, removed: int, unchanged: int, protected: int, conflicts: int, impact: array<string, list<string>>, unresolved?: bool}
     *
     * @throws ValidationException Ketika occurrence yang dibutuhkan tidak dapat
     *                             dipulihkan secara aman; transaksi di-rollback.
     */
    public function reconcile(PmSchedule $schedule): array
    {
        $machineId = (int) $schedule->checksheetMachine()->firstOrFail()->machine_id;

        return DB::transaction(function () use ($schedule, $machineId): array {
            // Kontrak reconciler langsung tetap Machine-first agar kompatibel
            // dengan writer lifecycle yang sudah ada (Machine -> Schedule).
            $machine = Machine::query()
                ->where('id', $machineId)
                ->lockForUpdate()
                ->firstOrFail();

            // Otoritas Schedule memakai lifecycle_status, bukan boolean legacy saja,
            // agar era PAUSED/ENDED tidak pernah menjadi target mutasi.
            $lockedSchedule = PmSchedule::query()
                ->where('lifecycle_status', 'active')
                ->whereKey($schedule->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedSchedule === null) {
                return $this->dormantResult();
            }

            $plan = $this->plan($lockedSchedule, $this->attributesOf($lockedSchedule), null, $machine, true);

            // Kewajiban PM yang dibutuhkan tetapi belum dapat dipulihkan aman
            // memblokir seluruh penyimpanan, bukan dilaporkan sukses.
            if ($plan['result']['unresolved'] ?? false) {
                return $plan['result'];
            }

            $this->applyPlan($lockedSchedule, $machine, $plan);

            return $plan['result'];
        });
    }

    public function preview(PmSchedule $schedule): array
    {
        $persisted = PmSchedule::query()->find($schedule->getKey());

        if ($persisted === null || $persisted->operational_from === null) {
            return $this->unresolvedResult();
        }

        return $this->plan($persisted, $this->attributesOf($persisted))['result'];
    }

    /**
     * Keputusan occurrence untuk konfigurasi jadwal tujuan. Tidak menulis
     * database, sehingga Preview dan Apply dapat menilai konfigurasi baru
     * sebelum persist.
     *
     * `$checksheetActive` null membaca checksheet tersimpan. Caller Apply yang
     * sudah memegang lock Checksheet wajib mengirim status tujuan eksplisit.
     *
     * @param  array{frequency_type: string, weekly_days: array<int, int>|null, monthly_day: int|null, operational_from: string|null, start_date: string|null, generate_until: string|null}  $attributes
     * @return array{result: array<string, mixed>, restore_ids: list<int>, cancel_ids: list<int>, create_dates: list<string>, schedule_id?: int, machine_id?: int}
     */
    public function plan(
        PmSchedule $schedule,
        array $attributes,
        ?bool $checksheetActive = null,
        ?Machine $lockedMachine = null,
        bool $lockOccurrences = false,
    ): array {
        if ($attributes['operational_from'] === null) {
            return $this->emptyPlan($this->unresolvedResult());
        }

        $machine = $lockedMachine ?? $schedule->checksheetMachine()->firstOrFail()->machine()->firstOrFail();

        $plan = $this->isLive($schedule, $machine, $checksheetActive)
            ? $this->classify($schedule, $machine, $attributes, $lockOccurrences)
            : $this->emptyPlan($this->dormantResult());

        if ($lockOccurrences) {
            $plan['schedule_id'] = (int) $schedule->id;
            $plan['machine_id'] = (int) $machine->id;
        }

        return $plan;
    }

    /**
     * Threshold yang disetujui: occurrence terdesain yang tidak dapat dipulihkan
     * dengan ID sama menandakan recovery belum tersedia pada Slice 1.
     *
     * @throws ValidationException
     */
    public function assertApplicable(array $result): void
    {
        if ($result['unresolved'] ?? false) {
            throw ValidationException::withMessages([
                'schedule' => 'Tanggal awal operasional wajib diisi sebelum menerapkan jadwal.',
            ]);
        }

        if ($result['conflicts'] > 0) {
            throw ValidationException::withMessages([
                'schedule' => 'Perubahan jadwal belum dapat diterapkan karena occurrence membutuhkan pemulihan yang belum aman.',
            ]);
        }
    }

    /** @param  array<string, mixed>  $result  */
    private function emptyPlan(array $result): array
    {
        return ['result' => $result, 'restore_ids' => [], 'cancel_ids' => [], 'create_dates' => []];
    }

    private function isLive(PmSchedule $schedule, Machine $machine, ?bool $checksheetActive = null): bool
    {
        return $schedule->lifecycle_status === 'active'
            && $this->lifecyclePolicy->isLive('machine', (string) $machine->lifecycle_status)
            && ($checksheetActive
                ?? (bool) $schedule->checksheetMachine()->firstOrFail()->checksheet()->value('is_active'));
    }

    /** @return array{frequency_type: string, weekly_days: array<int, int>|null, monthly_day: int|null, operational_from: string|null, start_date: string|null, generate_until: string|null} */
    public function attributesOf(PmSchedule $schedule): array
    {
        return [
            'frequency_type' => (string) $schedule->frequency_type,
            'weekly_days' => $schedule->weekly_days,
            'monthly_day' => $schedule->monthly_day,
            'operational_from' => $schedule->operational_from?->toDateString(),
            'start_date' => $schedule->start_date?->toDateString(),
            'generate_until' => $schedule->generate_until?->toDateString(),
        ];
    }

    /** @return array{examined: int, created: int, restored: int, removed: int, unchanged: int, protected: int, conflicts: int, impact: array<string, list<string>>, unresolved: bool} */
    private function unresolvedResult(): array
    {
        return [
            ...$this->zeroCounts(),
            'unresolved' => true,
        ];
    }

    /**
     * Hasil nol untuk parent non-live: baris tersimpan dipertahankan apa adanya.
     *
     * @return array{examined: int, created: int, restored: int, removed: int, unchanged: int, protected: int, conflicts: int, impact: array<string, list<string>>}
     */
    private function dormantResult(): array
    {
        return $this->zeroCounts();
    }

    /** @return array{examined: int, created: int, restored: int, removed: int, unchanged: int, protected: int, conflicts: int, impact: array<string, list<string>>} */
    private function zeroCounts(): array
    {
        return [
            'examined' => 0,
            'created' => 0,
            'restored' => 0,
            'removed' => 0,
            'unchanged' => 0,
            'protected' => 0,
            'conflicts' => 0,
            'impact' => [
                'created' => [],
                'restored' => [],
                'removed' => [],
                'retained' => [],
                'protected' => [],
                'conflict' => [],
            ],
        ];
    }

    /**
     * @param  array{frequency_type: string, weekly_days: array<int, int>|null, monthly_day: int|null, operational_from: string|null, start_date: string|null, generate_until: string|null}  $attributes
     * @return array{result: array<string, mixed>, restore_ids: list<int>, cancel_ids: list<int>, create_dates: list<string>}
     */
    private function classify(PmSchedule $schedule, Machine $machine, array $attributes, bool $lockOccurrences): array
    {
        $businessToday = BusinessDate::today();
        $businessDate = $businessToday->toDateString();

        $floor = $this->materializationFloor($schedule, $machine, $attributes, $businessToday);

        if ($floor === null) {
            return $this->emptyPlan($this->unresolvedResult());
        }

        // Perubahan awal operasional dapat membatalkan jadwal dalam jendela lama.
        // Batas reactivation tetap melindungi histori dari era sebelum aktif lagi.
        $previousFloor = $this->materializationFloor($schedule, $machine, $this->attributesOf($schedule), $businessToday);
        $reconciliationStart = min($floor->toDateString(), $previousFloor?->toDateString() ?? $floor->toDateString());

        // Konfigurasi yang dinilai adalah konfigurasi tujuan, bukan state lama.
        $desiredDates = PmScheduleDateGenerator::generate([
            'frequency_type' => $attributes['frequency_type'],
            'weekly_days' => $attributes['weekly_days'] ?? [],
            'monthly_day' => $attributes['monthly_day'],
            'start_date' => $floor->toDateString(),
            'generate_until' => $attributes['generate_until'],
        ]);
        $missingDates = array_fill_keys($desiredDates, true);

        $query = PmScheduleDate::query()
            ->withTrashed()
            ->where('pm_schedule_id', $schedule->id)
            ->orderBy('id');

        if ($lockOccurrences) {
            $query->lockForUpdate();
        } else {
            $query->withCount([
                'executions as executions_with_trashed_count' => fn (Builder $query) => $query->withTrashed(),
            ]);
        }

        $dateRows = $query->get();
        $executedDateIds = $lockOccurrences && $dateRows->isNotEmpty()
            ? PmExecution::withTrashed()
                ->whereIntegerInRaw('pm_schedule_date_id', $dateRows->modelKeys())
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('pm_schedule_date_id')
                ->flip()
            : collect();

        $result = $this->zeroCounts();
        $restoreIds = [];
        $cancelIds = [];
        $conflictDates = [];

        foreach ($dateRows as $dateRow) {
            $date = $dateRow->scheduled_date->toDateString();

            // `examined` mencakup seluruh baris tersimpan agar diagnosis dan
            // idempotensi tetap terlihat, tetapi tanggal lampau tidak disentuh.
            $result['examined']++;

            if ($date < $businessDate) {
                continue;
            }

            $isDesired = isset($missingDates[$date]);
            $hasExecution = $lockOccurrences
                ? $executedDateIds->has($dateRow->id)
                : (int) $dateRow->executions_with_trashed_count > 0;

            if (! $isDesired) {
                if ($date >= $reconciliationStart && $this->canCancelOccurrence($dateRow, $hasExecution, $businessDate)) {
                    $cancelIds[] = (int) $dateRow->id;
                    $result['removed']++;
                    $result['impact']['removed'][] = $date;
                } elseif (! $dateRow->trashed()) {
                    // Terlihat, tidak dibutuhkan, tetapi tidak eligible dibatalkan:
                    // overdue/missed/status aktif/berexecution.
                    $result['protected']++;
                    $result['impact']['protected'][] = $date;
                }

                continue;
            }

            unset($missingDates[$date]);

            if (! $dateRow->trashed()) {
                $result['unchanged']++;
                $result['impact']['retained'][] = $date;

                continue;
            }

            if ($this->canRestoreOccurrence($dateRow, $hasExecution)) {
                $restoreIds[] = (int) $dateRow->id;
                $result['restored']++;
                $result['impact']['restored'][] = $date;

                continue;
            }

            // Desired tetapi tidak dapat dipulihkan dengan ID sama = recovery.
            $result['conflicts']++;
            $conflictDates[] = $date;
        }

        $createDates = [];
        foreach (array_keys($missingDates) as $date) {
            $result['created']++;
            $result['impact']['created'][] = $date;
            $createDates[] = $date;
        }

        $result['impact']['conflict'] = $conflictDates;

        return [
            'result' => $result,
            'restore_ids' => $restoreIds,
            'cancel_ids' => $cancelIds,
            'create_dates' => $createDates,
        ];
    }

    /**
     * @param  array{result: array<string, mixed>, restore_ids: list<int>, cancel_ids: list<int>, create_dates: list<string>, schedule_id?: int, machine_id?: int}  $plan
     */
    public function applyPlan(PmSchedule $schedule, Machine $machine, array $plan): void
    {
        $this->assertApplicable($plan['result']);
        if (DB::transactionLevel() === 0
            || ($plan['schedule_id'] ?? null) !== (int) $schedule->id
            || ($plan['machine_id'] ?? null) !== (int) $machine->id) {
            throw new \LogicException('Rencana jadwal harus dibuat untuk Schedule dan Machine yang terkunci.');
        }

        $dates = $schedule->scheduleDates()->withTrashed();
        $businessDate = BusinessDate::today()->toDateString();

        foreach ($plan['cancel_ids'] as $index => $id) {
            $row = (clone $dates)->lockForUpdate()->findOrFail($id);
            if ($row->scheduled_date->toDateString() !== $plan['result']['impact']['removed'][$index]
                || ! $this->canCancelOccurrence($row, $this->hasLockedExecution($row), $businessDate)
                || ! $row->delete()) {
                $this->rejectChangedOccurrence();
            }
        }

        foreach ($plan['restore_ids'] as $index => $id) {
            $row = (clone $dates)->lockForUpdate()->findOrFail($id);
            if ($row->scheduled_date->toDateString() !== $plan['result']['impact']['restored'][$index]
                || ! $this->canRestoreOccurrence($row, $this->hasLockedExecution($row))
                || ! $row->restore()) {
                $this->rejectChangedOccurrence();
            }
        }

        $generatedAt = now();

        foreach ($plan['create_dates'] as $date) {
            $this->createOccurrence($schedule, $machine, $date, $generatedAt);
        }
    }

    /**
     * Materialisasi satu tanggal setelah Submit. Pemanggil sudah mengunci Machine
     * dan menghitung tanggal dari recurrence Schedule; konflik historis dilewati.
     */
    public function materializeDate(PmSchedule $schedule, Machine $machine, string $date): void
    {
        if (! $this->isLive($schedule, $machine)) {
            return;
        }

        $floor = $this->materializationFloor($schedule, $machine, $this->attributesOf($schedule), BusinessDate::today());
        if ($floor === null || $date < $floor->toDateString()
            || $schedule->generate_until === null || $date > $schedule->generate_until->toDateString()) {
            return;
        }

        $row = $schedule->scheduleDates()->withTrashed()
            ->whereDate('scheduled_date', $date)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            $this->createOccurrence($schedule, $machine, $date, now());
        } elseif ($row->trashed() && $this->canRestoreOccurrence($row, $this->hasLockedExecution($row))) {
            if (! $row->restore()) {
                $this->rejectChangedOccurrence();
            }
        }
    }

    /** @param array{operational_from: string|null, start_date: string|null} $attributes */
    private function materializationFloor(PmSchedule $schedule, Machine $machine, array $attributes, Carbon $businessToday): ?Carbon
    {
        return $this->lifecyclePolicy->materializationFloor(
            $attributes['operational_from'] !== null ? Carbon::parse($attributes['operational_from']) : null,
            $attributes['start_date'] !== null ? Carbon::parse($attributes['start_date']) : null,
            $machine->effective_live_from,
            $schedule->effective_live_from,
            $businessToday,
        );
    }

    private function createOccurrence(PmSchedule $schedule, Machine $machine, string $date, Carbon $generatedAt): void
    {
        $row = $schedule->scheduleDates()->create([
            'machine_id' => (int) $machine->id,
            'scheduled_date' => $date,
            'status' => 'scheduled',
            'status_changed_at' => null,
            'generated_at' => $generatedAt,
        ]);
        if (! $row->exists) {
            $this->rejectChangedOccurrence();
        }
    }

    private function hasLockedExecution(PmScheduleDate $row): bool
    {
        return $row->executions()->withTrashed()->lockForUpdate()->first(['id']) !== null;
    }

    private function rejectChangedOccurrence(): never
    {
        throw ValidationException::withMessages([
            'schedule' => 'Occurrence berubah saat rencana diterapkan. Tinjau ulang jadwal.',
        ]);
    }

    private function canCancelOccurrence(
        PmScheduleDate $dateRow,
        bool $hasExecution,
        string $businessDate,
    ): bool {
        return ! $dateRow->trashed()
            && $dateRow->status === 'scheduled'
            && ! $hasExecution
            && $dateRow->scheduled_date->toDateString() > $businessDate;
    }

    private function canRestoreOccurrence(PmScheduleDate $dateRow, bool $hasExecution): bool
    {
        return $dateRow->trashed()
            && $dateRow->status === 'scheduled'
            && ! $hasExecution;
    }
}
