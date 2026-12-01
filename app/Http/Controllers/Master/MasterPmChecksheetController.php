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
use App\Services\Auth\PrimeAuthService;
use App\Services\Master\PmChecksheetService;
use App\Services\Master\PmScheduleUpdateService;
use App\Services\PM\StalePreviewException;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

class MasterPmChecksheetController extends Controller
{
    public function __construct(
        protected PmChecksheetService $checksheetService,
        protected PmScheduleUpdateService $scheduleUpdateService,
        protected PrimeAuthService $primeAuth,
    ) {}

    public function index(Request $request): View|InertiaResponse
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

        if ($this->usesVueFrontend()) {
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

        return view('pages.master.checksheet.index', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'checksheets' => $checksheets,
            'locations' => $locations,
            'machines' => $machines,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'location_id' => $locationId > 0 ? $locationId : null,
                'machine_id' => $machineId > 0 ? $machineId : null,
            ],
        ]);
    }

    public function create(Request $request): View|InertiaResponse
    {
        if ($this->usesVueFrontend()) {
            return Inertia::render('Master/Checksheet/Form', $this->formProps($request, null));
        }

        return view('pages.master.checksheet.create', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'machines' => $this->availableMachines(),
            'actionOptions' => $this->availableActions(),
        ]);
    }

    public function store(StorePmChecksheetRequest $request): RedirectResponse
    {
        $checksheet = $this->checksheetService->create($request, $request->validated());

        return redirect()
            ->route('master-checksheet.show', $checksheet->id)
            ->with('flash_success', 'Checksheet berhasil ditambahkan.');
    }

    public function show(Request $request, int $checksheetId): View
    {
        $checksheet = $this->findChecksheet($checksheetId);

        return view('pages.master.checksheet.show', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'checksheet' => $checksheet,
            'schedulePreview' => $this->checksheetService->previewScheduleDates($checksheet),
        ]);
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
            ->with('flash_success', 'Sinkronisasi jadwal PM berhasil diterapkan.');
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

    public function edit(Request $request, int $checksheetId): View|InertiaResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);

        if ($this->usesVueFrontend()) {
            return Inertia::render('Master/Checksheet/Form', $this->formProps($request, $checksheet));
        }

        return view('pages.master.checksheet.edit', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'checksheet' => $checksheet,
            'machines' => $this->availableMachines($checksheet),
            'initialPayload' => $this->checksheetService->toWizardPayload($checksheet),
            'actionOptions' => $this->availableActions($checksheet),
        ]);
    }

    public function update(UpdatePmChecksheetRequest $request, int $checksheetId): RedirectResponse
    {
        $checksheet = $this->findChecksheet($checksheetId);
        $this->checksheetService->update($request, $checksheet, $request->validated());

        return redirect()
            ->route('master-checksheet.show', $checksheet->id)
            ->with('flash_success', 'Checksheet berhasil diperbarui.');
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

    /** Cutover Vue hanya aktif di environment development/QA; produksi tetap Blade. */
    protected function usesVueFrontend(): bool
    {
        return in_array(config('app.env'), ['local', 'testing', 'qa'], true);
    }

    /** Endpoint kandidat tidak boleh terbuka di produksi. */
    protected function assertCandidateEnvironment(): void
    {
        abort_unless($this->usesVueFrontend(), 404);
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
}
