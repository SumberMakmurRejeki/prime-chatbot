<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\PreviewScheduleUpdateRequest;
use App\Http\Requests\Master\StorePmChecksheetRequest;
use App\Http\Requests\Master\UpdatePmChecksheetRequest;
use App\Models\Location;
use App\Models\Machine;
use App\Models\PmAction;
use App\Models\PmChecksheet;
use App\Services\Master\PmChecksheetService;
use App\Services\Master\PmScheduleUpdateService;
use App\Services\PM\StalePreviewException;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

class MasterPmChecksheetController extends Controller
{
    public function __construct(
        protected PmChecksheetService $checksheetService,
        protected PmScheduleUpdateService $scheduleUpdateService,
    ) {}

    public function index(Request $request): InertiaResponse
    {
        $status = $request->string('status')->toString();
        $search = trim($request->string('search')->toString());
        $locationId = $request->integer('location_id');
        $machineId = $request->integer('machine_id');

        $checksheets = PmChecksheet::query()
            ->with([
                'machineAssignments.machine.location',
                'machineAssignments.parts.standards',
                'machineAssignments.schedules',
            ])
            ->withCount('machineAssignments')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($subQuery) use ($search): void {
                    $subQuery
                        ->where('checksheet_code', 'like', "%{$search}%")
                        ->orWhere('checksheet_name', 'like', "%{$search}%");
                });
            })
            ->when($status !== '', fn ($query) => $query->where('is_active', $status === 'active'))
            ->when($locationId > 0, function ($query) use ($locationId): void {
                $query->whereHas('machineAssignments.machine', fn ($machineQuery) => $machineQuery->where('location_id', $locationId));
            })
            ->when($machineId > 0, function ($query) use ($machineId): void {
                $query->whereHas('machineAssignments', fn ($assignmentQuery) => $assignmentQuery->where('machine_id', $machineId));
            })
            ->orderBy('checksheet_code')
            ->paginate(10)
            ->withQueryString();

        $locations = Location::query()->active()->orderBy('location_name')->get(['id', 'location_name']);
        $machines = Machine::query()->active()->orderBy('machine_code')->get(['id', 'machine_code', 'machine_name']);

        return Inertia::render('Master/Checksheet/Index', [
            'checksheets' => $checksheets->through(fn (PmChecksheet $checksheet): array => [
                'id' => $checksheet->id,
                'code' => $checksheet->checksheet_code,
                'name' => $checksheet->checksheet_name,
                'is_active' => (bool) $checksheet->is_active,
                'machine_count' => $checksheet->machineAssignments->count(),
                'part_count' => $checksheet->machineAssignments->sum(fn ($assignment) => $assignment->parts->count()),
                'standard_count' => $checksheet->machineAssignments->sum(fn ($assignment) => $assignment->parts->sum(fn ($part) => $part->standards->count())),
                'schedule_label' => $checksheet->machineAssignments->first()?->schedules->first()?->frequency_type,
                'show_url' => route('master-checksheet.show', $checksheet->id),
                'edit_url' => route('master-checksheet.edit', $checksheet->id),
                'status_url' => route($checksheet->is_active ? 'master-checksheet.deactivate' : 'master-checksheet.activate', $checksheet->id),
                'delete_url' => route('master-checksheet.destroy', $checksheet->id),
            ]),
            'filters' => [
                'search' => $search,
                'status' => $status,
                'location_id' => $locationId > 0 ? $locationId : null,
                'machine_id' => $machineId > 0 ? $machineId : null,
            ],
            'locations' => $locations->map(fn (Location $location): array => [
                'id' => (int) $location->id,
                'name' => $location->location_name,
            ])->values(),
            'machines' => $machines->map(fn (Machine $machine): array => [
                'id' => (int) $machine->id,
                'code' => $machine->machine_code,
                'name' => $machine->machine_name,
            ])->values(),
            'urls' => [
                'index' => route('master-checksheet.index'),
                'create' => route('master-checksheet.create'),
                'actions' => route('master-checksheet.actions.index'),
            ],
            'flash' => [
                'success' => $request->session()->get('flash_success'),
                'error' => $request->session()->get('flash_error'),
            ],
            ...$this->shellProps(),
        ]);
    }

    public function create(Request $request): InertiaResponse
    {
        return Inertia::render('Master/Checksheet/Form', $this->formProps($request, null));
    }

    public function store(StorePmChecksheetRequest $request): RedirectResponse
    {
        $checksheet = $this->checksheetService->create($request, $request->validated());

        return redirect()
            ->route('master-checksheet.show', $checksheet->id)
            ->with('flash_success', 'Perubahan berhasil disimpan.');
    }

    public function show(Request $request, int $checksheetId): InertiaResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);

        return Inertia::render('Master/Checksheet/Show', $this->detailProps($request, $checksheet));
    }

    public function reconcileScheduleDates(Request $request, int $checksheetId): RedirectResponse
    {
        $request->validate([
            'confirmed' => ['accepted'],
        ]);
        $checksheet = $this->findChecksheet($checksheetId);

        try {
            $this->checksheetService->reconcileScheduleDates($request, $checksheet);
        } catch (DomainException $exception) {
            return redirect()
                ->route('master-checksheet.show', $checksheet->id)
                ->with('flash_error', $exception->getMessage());
        } catch (Throwable) {
            return redirect()
                ->route('master-checksheet.show', $checksheet->id)
                ->with('flash_error', 'Terjadi kesalahan saat menerapkan sinkronisasi jadwal PM. Silakan coba lagi.');
        }

        return redirect()
            ->route('master-checksheet.show', $checksheet->id)
            ->with('flash_success', 'Perubahan berhasil disimpan.');
    }

    /**
     * Preview dampak perubahan jadwal tanpa menulis ke database.
     *
     * Mengembalikan JSON berisi klasifikasi tanggal (created/removed/protected/conflict),
     * token fingerprint, dan status. Token harus dikirim kembali saat apply.
     */
    public function previewScheduleUpdate(PreviewScheduleUpdateRequest $request, int $checksheetId): JsonResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);

        // Request khusus sudah mengubah wizard_payload menjadi array.
        $schedule = $request->input('wizard_payload.schedule', []);

        $result = $this->scheduleUpdateService->preview($checksheet, $schedule);

        return response()->json($result);
    }

    /**
     * Terapkan perubahan jadwal dengan proteksi transaksi, lock, dan fingerprint.
     *
     * Memerlukan 'confirmed' dan 'token' dari preview sebelumnya.
     * Token yang kedaluwarsa (state berubah antara preview dan apply)
     * akan ditolak dan klien harus menjalankan preview ulang.
     */
    public function applyScheduleUpdate(PreviewScheduleUpdateRequest $request, int $checksheetId): JsonResponse
    {
        // Validasi konfirmasi dari klien.
        if (! $request->input('confirmed')) {
            return response()->json(['message' => 'Konfirmasi diperlukan untuk menerapkan perubahan.'], 422);
        }

        // Validasi token dari klien.
        $token = $request->input('token');
        if (empty($token)) {
            return response()->json(['message' => 'Token preview diperlukan. Jalankan preview terlebih dahulu.'], 422);
        }

        $checksheet = $this->findChecksheet($checksheetId);

        // Request khusus sudah mengubah wizard_payload menjadi array.
        $schedule = $request->input('wizard_payload.schedule', []);
        try {
            $result = $this->scheduleUpdateService->apply($checksheet, $schedule, $token);

            return response()->json($result, ($result['status'] ?? null) === 'unresolved' ? 422 : 200);
        } catch (StalePreviewException) {
            // Token kedaluwarsa: jalankan preview ulang untuk menghasilkan
            // token baru dan klasifikasi terbaru, kirim ke klien.
            $freshPreview = $this->scheduleUpdateService->preview($checksheet, $schedule);

            return response()->json([
                'status' => 'stale',
                'message' => 'Preview sudah kedaluwarsa karena state database berubah. Silakan tinjau preview baru dan konfirmasi ulang.',
                'preview' => $freshPreview,
            ], 409);
        }
    }

    public function edit(Request $request, int $checksheetId): InertiaResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);

        return Inertia::render('Master/Checksheet/Form', $this->formProps($request, $checksheet));
    }

    public function update(UpdatePmChecksheetRequest $request, int $checksheetId): RedirectResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);
        $this->checksheetService->update($request, $checksheet, $request->validated());

        return redirect()
            ->route('master-checksheet.show', $checksheet->id)
            ->with('flash_success', 'Perubahan berhasil disimpan.');
    }

    public function deactivate(Request $request, int $checksheetId): RedirectResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);
        $this->checksheetService->deactivate($request, $checksheet);

        return redirect()
            ->route('master-checksheet.index')
            ->with('flash_success', 'Checksheet berhasil dinonaktifkan.');
    }

    public function activate(Request $request, int $checksheetId): RedirectResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);
        $this->checksheetService->activate($request, $checksheet);

        return redirect()
            ->route('master-checksheet.index')
            ->with('flash_success', 'Checksheet berhasil diaktifkan kembali.');
    }

    public function destroy(Request $request, int $checksheetId): RedirectResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);

        try {
            $this->checksheetService->delete($request, $checksheet);
        } catch (DomainException $e) {
            return redirect()
                ->route('master-checksheet.index')
                ->with('flash_error', $e->getMessage());
        }

        return redirect()
            ->route('master-checksheet.index')
            ->with('flash_success', 'Checksheet berhasil dihapus permanen.');
    }

    protected function findChecksheet(int $checksheetId): PmChecksheet
    {
        return PmChecksheet::query()
            ->with([
                'machineAssignments.machine.location',
                'machineAssignments.parts.standards.actions',
                'machineAssignments.schedules.scheduleDates',
            ])
            ->findOrFail($checksheetId);
    }

    protected function availableMachines(?PmChecksheet $checksheet = null)
    {
        $selectedMachineIds = $checksheet
            ? $checksheet->machineAssignments->pluck('machine_id')->all()
            : [];

        return Machine::query()
            ->with('location')
            ->where(function ($query) use ($selectedMachineIds): void {
                $query->where('is_active', true);

                if ($selectedMachineIds !== []) {
                    $query->orWhereIn('id', $selectedMachineIds);
                }
            })
            ->orderBy('machine_code')
            ->get(['id', 'location_id', 'machine_code', 'machine_name', 'is_active']);
    }

    protected function availableActions(?PmChecksheet $checksheet = null)
    {
        $selectedActionIds = $checksheet?->machineAssignments
            ->flatMap(fn ($assignment) => $assignment->parts)
            ->flatMap(fn ($part) => $part->standards)
            ->flatMap(fn ($standard) => $standard->actions)
            ->pluck('id')
            ->all() ?? [];

        return PmAction::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $selectedActionIds))
            ->orderBy('action_label')
            ->get(['id', 'action_label', 'category', 'is_active']);
    }

    /** @return array<string, mixed> */
    private function shellProps(): array
    {
        return [
            'manageAi' => Gate::allows('manage_ai'),
            'notificationEndpoints' => [
                'index' => route('admin-notifications.index'),
                'readAll' => route('admin-notifications.read-all'),
                'readTemplate' => route('admin-notifications.read', ['notificationId' => '__ID__']),
                'fallback' => route('master-checksheet.index'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function formProps(Request $request, ?PmChecksheet $checksheet): array
    {
        $isEdit = $checksheet !== null;
        $fallbackPayload = $checksheet ? $this->checksheetService->toWizardPayload($checksheet) : [];
        $id = $checksheet?->id;
        $oldInput = $request->session()->get('_old_input', []);
        $oldIsActive = array_key_exists('is_active', $oldInput) ? $oldInput['is_active'] : ($checksheet?->is_active ?? true);
        $normalizedIsActive = filter_var($oldIsActive, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return [
            'isEdit' => $isEdit,
            'checksheet' => [
                'id' => $id,
                'checksheet_code' => array_key_exists('checksheet_code', $oldInput) ? ($oldInput['checksheet_code'] ?? '') : ($checksheet?->checksheet_code ?? ''),
                'checksheet_name' => array_key_exists('checksheet_name', $oldInput) ? ($oldInput['checksheet_name'] ?? '') : ($checksheet?->checksheet_name ?? ''),
                'description' => array_key_exists('description', $oldInput) ? ($oldInput['description'] ?? '') : ($checksheet?->description ?? ''),
                'is_active' => $normalizedIsActive ?? (bool) ($checksheet?->is_active ?? true),
            ],
            'machines' => $this->availableMachines($checksheet)->map(fn ($machine): array => [
                'id' => (int) $machine->id,
                'code' => $machine->machine_code,
                'name' => $machine->machine_name,
                'location' => $machine->location?->location_name,
            ])->values(),
            'actions' => $this->availableActions($checksheet)->map(fn ($action): array => [
                'id' => (int) $action->id,
                'action_label' => $action->action_label,
                'category' => $action->category,
                'is_active' => (bool) $action->is_active,
            ])->values(),
            'presetIndexUrl' => route('master-checksheet.action-presets.index'),
            'originalMachineIds' => array_map('intval', $fallbackPayload['selected_machine_ids'] ?? []),
            'originalSchedule' => $isEdit ? ($fallbackPayload['schedule'] ?? null) : null,
            'payload' => $this->oldPayload($request, $fallbackPayload),
            'indexUrl' => route('master-checksheet.index'),
            'submitUrl' => $isEdit ? route('master-checksheet.vue-candidate.update', $id) : route('master-checksheet.vue-candidate.store'),
            'showUrl' => $isEdit ? route('master-checksheet.show', $id) : null,
            'previewUrl' => $isEdit ? route('master-checksheet.vue-candidate.preview-schedule-update', $id) : null,
            'scheduleDatesUrl' => route('master-checksheet.vue-candidate.preview-schedule-dates'),
            'applyUrl' => $isEdit ? route('master-checksheet.vue-candidate.apply-schedule-update', $id) : null,
            'actionStoreUrl' => route('master-checksheet.actions.store'),
            ...$this->shellProps(),
        ];
    }

    /** @return array<string, mixed> */
    private function oldPayload(Request $request, array $fallback): array
    {
        $raw = $request->old('wizard_payload');
        if (! is_string($raw)) {
            return $fallback;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : $fallback;
    }

    /**
     * Membangun kontrak props halaman detail Vue dari data tersimpan.
     *
     * Seluruh nilai berasal dari database dan service; klien hanya menampilkan.
     * Rekonsiliasi jadwal bersifat opsional dan baru dihitung saat diminta.
     *
     * @return array<string, mixed>
     */
    protected function detailProps(Request $request, PmChecksheet $checksheet): array
    {
        $dormantAssignments = (array) $request->session()->get('dormant_assignments', []);

        return [
            'checksheet' => [
                'id' => (int) $checksheet->id,
                'code' => $checksheet->checksheet_code,
                'name' => $checksheet->checksheet_name,
                'description' => $checksheet->description,
                'is_active' => (bool) $checksheet->is_active,
                'machine_count' => $checksheet->machineAssignments->count(),
            ],
            'machines' => $checksheet->machineAssignments
                ->sortBy(fn ($assignment): string => (string) $assignment->machine?->machine_code)
                ->values()
                ->map(fn ($assignment): array => $this->detailMachineProps($assignment))
                ->all(),
            'reconcile' => Inertia::optional(
                fn (): array => $this->reconcileProps(
                    $checksheet,
                    $this->checksheetService->previewScheduleDates($checksheet),
                ),
            ),
            'dormantAssignments' => collect($dormantAssignments)
                ->map(function (array $dormant) use ($checksheet): array {
                    $machine = $checksheet->machineAssignments
                        ->firstWhere('id', (int) ($dormant['assignment_id'] ?? 0))
                        ?->machine;

                    return [
                        'assignment_id' => (int) ($dormant['assignment_id'] ?? 0),
                        'machine_code' => $machine?->machine_code,
                        'machine_name' => $machine?->machine_name,
                        'reason' => $dormant['reason'] ?? 'Era Schedule berstatus ended.',
                        'instruction' => $dormant['instruction'] ?? 'Gunakan recommission eksplisit.',
                    ];
                })
                ->values()
                ->all(),
            'urls' => [
                'index' => route('master-checksheet.index'),
                'edit' => route('master-checksheet.edit', $checksheet->id),
                'delete' => route('master-checksheet.destroy', $checksheet->id),
                'reconcile' => route('master-checksheet.reconcile-schedule-dates', $checksheet->id),
            ],
            'flash' => [
                'success' => $request->session()->get('flash_success'),
                'error' => $request->session()->get('flash_error'),
            ],
            ...$this->shellProps(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailMachineProps($assignment): array
    {
        $machine = $assignment->machine;

        return [
            'id' => (int) $machine?->id,
            'code' => $machine?->machine_code,
            'name' => $machine?->machine_name,
            'location' => $machine?->location?->location_name,
            'schedules' => $assignment->schedules
                ->whereIn('lifecycle_status', ['active', 'paused'])
                ->values()
                ->map(fn ($schedule): array => [
                    'id' => (int) $schedule->id,
                    'frequency_type' => $schedule->frequency_type,
                    'weekly_days' => array_map('intval', $schedule->weekly_days ?? []),
                    'monthly_day' => $schedule->monthly_day === null ? null : (int) $schedule->monthly_day,
                    'operational_from' => $schedule->operational_from?->toDateString(),
                    'start_date' => $schedule->start_date?->toDateString(),
                    'generate_until' => $schedule->generate_until?->toDateString(),
                    'is_active' => (bool) $schedule->is_active,
                ])
                ->all(),
            'parts' => $assignment->parts
                ->map(fn ($part): array => [
                    'id' => (int) $part->id,
                    'name' => $part->part_name,
                    'description' => $part->description,
                    'is_active' => (bool) $part->is_active,
                    'standards' => $part->standards
                        ->map(fn ($standard): array => $this->detailStandardProps($standard))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailStandardProps($standard): array
    {
        $conditionOptions = [];
        $maintenanceOptions = [];

        foreach ($standard->actions as $action) {
            $semanticCode = $action->pivot?->semantic_code;
            $option = [
                'id' => (int) $action->id,
                'label' => $action->action_label,
                'semantic_code' => in_array($semanticCode, ['ok', 'ng'], true) ? $semanticCode : null,
            ];

            if ($action->category === 'condition' || $option['semantic_code'] !== null) {
                $conditionOptions[] = $option;
            } else {
                $maintenanceOptions[] = $option;
            }
        }

        return [
            'id' => (int) $standard->id,
            'name' => $standard->standard_name,
            'description' => $standard->description,
            'input_type' => $standard->input_type,
            'is_required' => (bool) $standard->is_required,
            'is_active' => (bool) $standard->is_active,
            'unit' => $standard->unit,
            'target_value' => $standard->target_value,
            'min_value' => $standard->min_value,
            'max_value' => $standard->max_value,
            'condition_options' => $conditionOptions,
            'maintenance_options' => $maintenanceOptions,
            'legacy_options' => $standard->actions->isEmpty()
                ? collect($standard->action_options ?? [])
                    ->filter(fn ($option): bool => is_string($option) && trim($option) !== '')
                    ->values()
                    ->all()
                : [],
        ];
    }

    /**
     * Aksi rekonsiliasi detail hanya ditawarkan bila preview dapat diterapkan.
     *
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function reconcileProps(PmChecksheet $checksheet, array $preview): array
    {
        $state = match (true) {
            ! $checksheet->is_active => 'inactive',
            $preview['selected'] === 0 => 'empty',
            (bool) ($preview['unresolved'] ?? false) => 'unresolved',
            (bool) $preview['has_conflicts'] => 'conflict',
            ! $preview['has_changes'] => 'unchanged',
            default => 'ready',
        };
        $message = match ($state) {
            'inactive' => 'Checksheet nonaktif tidak dapat disinkronkan.',
            'empty' => 'Tidak ada jadwal PM aktif untuk disinkronkan.',
            'unresolved' => 'Tanggal mulai PM belum ditentukan. Atur tanggal mulai PM pada pengaturan jadwal.',
            'conflict' => 'Konflik jadwal ditemukan. Sinkronisasi tidak dapat diterapkan sampai seluruh tanggal terlindungi ditinjau.',
            'unchanged' => 'Tidak ada perubahan jadwal yang dapat diterapkan.',
            default => 'Tinjau dampak, lalu terapkan sinkronisasi jadwal.',
        };

        return [
            'state' => $state,
            'can_apply' => $state === 'ready',
            'message' => $message,
            'message_type' => match ($state) {
                'conflict' => 'error',
                'unchanged' => 'info',
                'ready' => 'info',
                default => 'warning',
            },
            'selected' => (int) $preview['selected'],
            'totals' => $preview['totals'],
            'schedules' => collect($preview['schedules'])
                ->map(fn (array $row): array => [
                    'id' => (int) $row['schedule']->id,
                    'machine_code' => $row['schedule']->checksheetMachine?->machine?->machine_code,
                    'machine_name' => $row['schedule']->checksheetMachine?->machine?->machine_name,
                    'frequency_type' => $row['schedule']->frequency_type,
                    'result' => $row['result'],
                ])
                ->values()
                ->all(),
        ];
    }
}
