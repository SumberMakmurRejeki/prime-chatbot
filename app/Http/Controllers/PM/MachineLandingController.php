<?php

namespace App\Http\Controllers\PM;

use App\Http\Controllers\Controller;
use App\Models\Breakdown;
use App\Models\Machine;
use App\Models\PmExecution;
use App\Models\PmScheduleDate;
use App\Services\Auth\PrimeAuthService;
use App\Services\PM\BusinessDate;
use App\Services\PM\MachineLandingService;
use App\Services\PM\PmExecutionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class MachineLandingController extends Controller
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
        protected MachineLandingService $machineLandingService,
        protected PmExecutionService $pmExecutionService,
    ) {}

    public function show(Request $request, Machine $machine): View|InertiaResponse
    {
        $machine->load('location');

        $landingData = $this->machineLandingService->build($machine);
        $role = $this->primeAuth->role($request);
        $backUrl = $role === 'operator'
            ? (string) $request->session()->get('machine_access_return_url', route('machine-access'))
            : url()->previous();

        // TASK-006 Slice C (koreksi B-3): alasan disable dipisahkan menurut
        // tujuannya. Blokir role/admin dan notice Machine non-live tidak pernah
        // dilewati; hanya blokir pekerjaan BARU yang dapat dilewati continuation.
        $pmExecutorDisabledReason = null;        // blokir role/admin
        $transactionDisabledReason = null;       // notice/blokir Machine non-live
        $pmExecutorNewWorkDisabledReason = null; // blokir pekerjaan baru

        if (! $machine->is_active) {
            $transactionDisabledReason = 'Mesin nonaktif. Transaksi baru tidak dapat dibuat. Mesin nonaktif tetap bisa dilihat, tetapi transaksi baru harus disabled.';
        } elseif ($role === 'admin') {
            $pmExecutorDisabledReason = 'Admin tidak mengerjakan PM Executor.';
        } elseif ($role === 'operator' && ! $landingData['hasActivePmSchedule']) {
            $pmExecutorNewWorkDisabledReason = 'Tidak ada jadwal PM aktif.';
        }

        // Profil Operator sudah memakai Inertia/Vuetify; profil Admin tetap
        // dirender Blade agar fallback dan perilaku existing tidak berubah.
        if ($role === 'operator') {
            return $this->operatorProfile($machine, $landingData, $backUrl);
        }

        // Flag ini hanya dipakai markup Blade; dihitung setelah early return
        // Operator agar resolveContinuableExecution tidak berjalan dua kali
        // (operatorProfile sudah memanggilnya lewat resolvePmAction).
        $pmExecutorContinuationAvailable = $role === 'operator'
            && $this->pmExecutionService->resolveContinuableExecution($machine) !== null;

        return view('pages.machine.show', [
            'machine' => $machine,
            'role' => $role,
            'actorName' => $this->primeAuth->name($request),
            'lastPm' => $landingData['lastPm'],
            'nextPm' => $landingData['nextPm'],
            'hasActivePmSchedule' => $landingData['hasActivePmSchedule'],
            'openBreakdowns' => $landingData['openBreakdowns'],
            'partOptions' => $landingData['partOptions'],
            'pmExecutorDisabledReason' => $pmExecutorDisabledReason,
            'transactionDisabledReason' => $transactionDisabledReason,
            'pmExecutorNewWorkDisabledReason' => $pmExecutorNewWorkDisabledReason,
            'pmExecutorContinuationAvailable' => $pmExecutorContinuationAvailable,
            'backUrl' => $backUrl,
        ]);
    }

    /**
     * Profil Operator memakai props server sebagai satu-satunya sumber keputusan
     * PM. Klasifikasi lanjut/baru/tidak tersedia dihitung service, bukan ditebak
     * frontend dari nextPm.
     *
     * @param  array<string, mixed>  $landingData
     */
    private function operatorProfile(Machine $machine, array $landingData, string $backUrl): InertiaResponse
    {
        $pmAction = $this->pmExecutionService->resolvePmAction($machine);
        $disabledReason = $this->pmActionReason($machine, $landingData, $pmAction);

        return Inertia::render('Machine/Show', [
            'machine' => [
                'code' => (string) $machine->machine_code,
                'name' => (string) $machine->machine_name,
                'location' => (string) ($machine->location?->location_name ?? '-'),
                'isActive' => (bool) $machine->is_active,
            ],
            'currentPm' => $this->currentPmProjection($landingData, $pmAction),
            'lastPm' => $this->executionProjection($landingData['lastPm']),
            'nextPm' => $this->occurrenceProjection($landingData['nextPm']),
            'pmAction' => [
                'type' => $pmAction['action'],
                'url' => $pmAction['action'] === 'unavailable' ? null : route('pm-executor.show', $machine),
                'reason' => $disabledReason,
            ],
            'backUrl' => $backUrl,
            'breakdown' => [
                'openCount' => $landingData['openBreakdowns']->count(),
                'inputUrl' => route('machines.breakdown-input', $machine),
                'enabled' => (bool) $machine->is_active,
                'items' => $landingData['openBreakdowns']->map(static fn (Breakdown $breakdown): array => [
                    'id' => (int) $breakdown->id,
                    'code' => (string) $breakdown->breakdown_code,
                    'partName' => (string) ($breakdown->part_name_snapshot ?: ($breakdown->custom_part_name ?: 'Part Lainnya')),
                    'problem' => (string) $breakdown->problem,
                    'time' => $breakdown->breakdown_at?->format('H:i'),
                    'pic' => (string) ($breakdown->created_by_name_snapshot ?: 'Unknown'),
                    'closeUrl' => route('machines.breakdown-close', $breakdown->id),
                ])->values()->all(),
            ],
            'flash' => [
                'success' => session('flash_success'),
                'error' => session('flash_error'),
                'info' => session('flash_info'),
            ],
        ]);
    }

    /**
     * Alasan ditampilkan hanya ketika pekerjaan memang tidak dapat dilanjutkan.
     *
     * @param  array<string, mixed>  $landingData
     * @param  array{action: 'continue'|'start'|'unavailable', reason: string|null, occurrence_id: int|null}  $pmAction
     */
    private function pmActionReason(Machine $machine, array $landingData, array $pmAction): ?string
    {
        if ($pmAction['action'] !== 'unavailable') {
            return null;
        }

        if (! $machine->is_active) {
            return 'Mesin nonaktif. PM baru tidak dapat dimulai.';
        }

        if (! $landingData['hasActivePmSchedule']) {
            return 'Tidak ada jadwal PM aktif.';
        }

        // Jadwal yang belum jatuh tempo bukan pekerjaan baru: Executor juga
        // menolaknya (BR-PM-SCH-001), jadi alasan harus menjelaskan tanggalnya.
        $nextPm = $landingData['nextPm'];
        if ($nextPm !== null
            && (string) $nextPm->scheduled_date?->toDateString() > BusinessDate::today()->toDateString()) {
            return 'PM terjadwal belum jatuh tempo. Pekerjaan dapat dimulai pada tanggal jadwalnya.';
        }

        return 'Pekerjaan PM belum tersedia untuk mesin ini.';
    }

    /**
     * @param  array<string, mixed>  $landingData
     * @param  array{action: 'continue'|'start'|'unavailable', reason: string|null, occurrence_id: int|null}  $pmAction
     * @return array{type: string, scheduledDate: ?string, status: string}|null
     */
    private function currentPmProjection(array $landingData, array $pmAction): ?array
    {
        if ($pmAction['action'] === 'continue') {
            $occurrence = $landingData['nextPm'];
            if ($occurrence !== null && (int) $occurrence->id === $pmAction['occurrence_id']) {
                return $this->occurrenceProjection($occurrence);
            }

            return [
                'type' => 'continue',
                'scheduledDate' => null,
                'status' => 'in_progress',
            ];
        }

        if ($pmAction['action'] === 'start') {
            $occurrence = $landingData['nextPm'];
            if ($occurrence !== null && (int) $occurrence->id === $pmAction['occurrence_id']) {
                return $this->occurrenceProjection($occurrence);
            }
        }

        return null;
    }

    /**
     * @return array{scheduledDate: ?string, status: string}|null
     */
    private function occurrenceProjection(?PmScheduleDate $occurrence): ?array
    {
        if ($occurrence === null) {
            return null;
        }

        return [
            'scheduledDate' => $occurrence->scheduled_date?->toDateString(),
            'status' => (string) $occurrence->status,
        ];
    }

    /**
     * @return array{submittedDate: ?string, status: string, statusLabel: string}|null
     */
    private function executionProjection(?PmExecution $execution): ?array
    {
        if ($execution === null) {
            return null;
        }

        $status = (string) $execution->status;

        return [
            'submittedDate' => $execution->submitted_at?->toDateString(),
            'status' => $status,
            'statusLabel' => self::statusLabel($status),
        ];
    }

    /**
     * Label status Indonesia tunggal untuk props Operator dan markup Blade
     * profil mesin, supaya copy kedua renderer tidak campur bahasa.
     */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'scheduled' => 'Terjadwal',
            'overdue' => 'Terlambat',
            'in_progress' => 'Sedang dikerjakan',
            'waiting_review' => 'Menunggu Review',
            'approved' => 'Disetujui',
            'missed' => 'Terlewat',
            default => Str::headline($status),
        };
    }

    public function openPmExecutor(Request $request, Machine $machine): RedirectResponse
    {
        $landingData = $this->machineLandingService->build($machine);

        if (! $machine->is_active) {
            return back()->with('flash_error', 'Mesin nonaktif. PM Executor tidak dapat dibuka.');
        }

        if ($this->primeAuth->role($request) !== 'operator') {
            return back()->with('flash_error', 'Hanya operator yang dapat mengakses PM Executor.');
        }

        if (! $landingData['hasActivePmSchedule']) {
            return back()->with('flash_error', 'Tidak ada jadwal PM aktif untuk mesin ini.');
        }

        return redirect()->route('pm-executor.show', $machine);
    }

    public function openBreakdownInput(Machine $machine): RedirectResponse
    {
        if (! $machine->is_active) {
            return back()->with('flash_error', 'Mesin nonaktif. Input breakdown tidak dapat dibuka.');
        }

        return back()->with('flash_info', 'Input breakdown akan dilanjutkan pada FASE 13.');
    }

    public function closeBreakdown(Breakdown $breakdown): RedirectResponse
    {
        $machine = $breakdown->machine;

        if (! $machine || ! $machine->is_active) {
            return back()->with('flash_error', 'Mesin nonaktif. Close breakdown tidak dapat diproses.');
        }

        if ($breakdown->status !== 'open') {
            return back()->with('flash_error', 'Breakdown ini sudah CLOSED.');
        }

        return redirect()->route('machines.breakdown-close', $breakdown->id);
    }
}
