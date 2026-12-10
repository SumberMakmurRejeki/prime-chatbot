<?php

namespace App\Http\Controllers\PM;

use App\Http\Controllers\Controller;
use App\Http\Requests\PM\StartPmExecutionRequest;
use App\Http\Requests\PM\StorePmExecutionRequest;
use App\Http\Requests\PM\UploadPmMediaRequest;
use App\Models\Machine;
use App\Models\PmExecution;
use App\Models\PmExecutionItem;
use App\Models\PmExecutionMedia;
use App\Services\Auth\PrimeAuthService;
use App\Services\PM\PmExecutionMediaService;
use App\Services\PM\PmExecutionService;
use App\Services\PM\StalePmExecutionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class PmExecutorController extends Controller
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
        protected PmExecutionService $pmExecutionService,
        protected PmExecutionMediaService $mediaService,
    ) {}

    public function show(Request $request, Machine $machine): View|RedirectResponse|InertiaResponse
    {
        // TASK-006 Slice C (koreksi B-3): execution canonical yang sudah dimulai
        // tetap dapat diselesaikan meski Machine non-live. Exception ini hanya
        // untuk operator; middleware role tetap menjadi authorization authority.
        $continuationAvailable = $this->primeAuth->role($request) === 'operator'
            && $this->pmExecutionService->resolveContinuableExecution($machine) !== null;

        if (! $machine->is_active && ! $continuationAvailable) {
            return redirect()
                ->route('machines.show', $machine)
                ->with('flash_error', 'Mesin nonaktif. PM Executor tidak dapat dibuka.');
        }

        try {
            $context = $this->pmExecutionService->getExecutorContext($machine, $this->executorV2Enabled());
        } catch (ValidationException $exception) {
            return redirect()
                ->route('machines.show', $machine)
                ->with('flash_error', $exception->validator->errors()->first() ?: 'PM Executor belum siap.');
        }

        // Preview V2 valid dirender Inertia untuk seluruh kontrak (contextual
        // maupun numeric non-contextual); execution Inertia hanya bila snapshot
        // beku V2 tersedia. Jalur legacy tetap memakai Blade.
        if ($context['execution'] === null
            && $this->executorV2Enabled()
        ) {
            return Inertia::render('PM/Executor/Show', $this->previewProps($machine, $context));
        }

        if ($context['execution']?->hasV2Definition()) {
            return Inertia::render('PM/Executor/Show', $this->executionProps($machine, $context));
        }

        return view('pages.pm.executor', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'machine' => $machine->load('location'),
            'scheduleDate' => $context['schedule_date'],
            'execution' => $context['execution'],
            'checksheetCode' => $context['checksheet_code'],
            'checksheetName' => $context['checksheet_name'],
            'parts' => $context['parts'],
            'mediaByPart' => $context['media_by_part'],
        ]);
    }

    /**
     * BR-PM-EXEC-004: Mulai PM adalah satu-satunya aksi yang membuat execution
     * canonical; payload hasil tidak dibaca dari request Start.
     */
    public function start(StartPmExecutionRequest $request, Machine $machine): RedirectResponse|JsonResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        $expectedOccurrenceId = $request->validated('expected_occurrence_id') !== null
            ? (int) $request->validated('expected_occurrence_id')
            : null;

        if ($expectedOccurrenceId !== null && ! $this->executorV2Enabled()) {
            throw ValidationException::withMessages([
                'machine' => 'PM Executor V2 belum diaktifkan.',
            ]);
        }

        try {
            $execution = $this->pmExecutionService->startExecutionOnly(
                request: $request,
                machine: $machine,
                operator: $operator,
                expectedOccurrenceId: $expectedOccurrenceId,
            );
        } catch (StalePmExecutionException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 409);
            }

            return back()->with('flash_error', $exception->getMessage())->withInput();
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->validator->errors()->first(), 'errors' => $exception->errors()], 422);
            }

            return back()->withErrors($exception->errors())->withInput();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'PM berhasil dimulai.',
                'execution' => ['id' => (int) $execution->id, 'revision' => (int) $execution->revision, 'status' => (string) $execution->status],
                'show_url' => route('pm-executor.show', $machine),
            ]);
        }

        return redirect()->route('pm-executor.show', $machine)->with('flash_success', 'PM berhasil dimulai.');
    }

    public function saveDraft(StorePmExecutionRequest $request, Machine $machine): RedirectResponse|JsonResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        try {
            $execution = $this->pmExecutionService->saveDraft(
                request: $request,
                machine: $machine,
                operator: $operator,
                actionValues: (array) $request->validated('execution_action', []),
                clearValues: (array) $request->validated('execution_clear', []),
                numberValues: (array) $request->validated('execution_number', []),
                partNotes: (array) $request->validated('part_notes', []),
                expectedRevision: (int) $request->validated('expected_revision'),
                contextualValues: (array) $request->validated('execution_contextual', []),
                standardNotes: (array) $request->validated('standard_notes', []),
                executionId: $request->validated('execution_id') !== null ? (int) $request->validated('execution_id') : null,
            );
        } catch (StalePmExecutionException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 409);
            }

            return back()->with('flash_error', $exception->getMessage())->withInput();
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->validator->errors()->first(), 'errors' => $exception->errors()], 422);
            }

            return back()->withErrors($exception->errors())->withInput();
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Draft PM berhasil disimpan.', 'execution' => ['id' => (int) $execution->id, 'revision' => (int) $execution->revision, 'status' => (string) $execution->status]]);
        }

        return redirect()->route('pm-executor.show', $machine)->with('flash_success', 'Draft PM berhasil disimpan.');
    }

    public function submit(StorePmExecutionRequest $request, Machine $machine): RedirectResponse|JsonResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        try {
            $execution = $this->pmExecutionService->submit(
                request: $request,
                machine: $machine,
                operator: $operator,
                actionValues: (array) $request->validated('execution_action', []),
                clearValues: (array) $request->validated('execution_clear', []),
                numberValues: (array) $request->validated('execution_number', []),
                partNotes: (array) $request->validated('part_notes', []),
                expectedRevision: (int) $request->validated('expected_revision'),
                contextualValues: (array) $request->validated('execution_contextual', []),
                standardNotes: (array) $request->validated('standard_notes', []),
                confirmMaintenanceNone: (bool) $request->validated('confirm_maintenance_none', false),
                executionId: $request->validated('execution_id') !== null ? (int) $request->validated('execution_id') : null,
            );
        } catch (StalePmExecutionException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 409);
            }

            return back()->with('flash_error', $exception->getMessage())->withInput();
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->validator->errors()->first(), 'errors' => $exception->errors()], 422);
            }

            return back()->withErrors($exception->errors())->withInput();
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'PM berhasil disubmit dan menunggu review admin.', 'execution' => ['id' => (int) $execution->id, 'revision' => (int) $execution->revision, 'status' => (string) $execution->status]]);
        }

        return redirect()->route('machines.show', $machine)->with('flash_success', 'PM berhasil disubmit dan menunggu review admin.');
    }

    public function uploadMedia(UploadPmMediaRequest $request, Machine $machine): RedirectResponse|JsonResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        $partId = $request->validated('part_id') !== null ? (int) $request->validated('part_id') : null;
        $executionItemId = $request->validated('execution_item_id') !== null
            ? (int) $request->validated('execution_item_id')
            : null;
        $executionPartId = $request->validated('execution_part_id') !== null
            ? (int) $request->validated('execution_part_id')
            : null;
        $file = $request->file('media_file');
        if (! $file) {
            return redirect()->route('pm-executor.show', $machine)->with('flash_error', 'File media tidak ditemukan.');
        }

        $expectedExecutionId = $request->validated('execution_id') !== null
            ? (int) $request->validated('execution_id')
            : null;
        $storedPath = null;
        $storedExecutionId = null;

        try {
            $media = $this->pmExecutionService->withCanonicalInProgressExecution(
                $machine,
                $expectedExecutionId,
                function ($execution) use ($request, $machine, $operator, $partId, $executionItemId, $executionPartId, $file, $expectedExecutionId, &$storedPath, &$storedExecutionId) {
                    $storedExecutionId = (int) $execution->id;
                    if ($execution->hasV2Definition() && $expectedExecutionId === null) {
                        throw ValidationException::withMessages([
                            'execution_id' => 'Identitas execution wajib dikirim untuk media PM V2.',
                        ]);
                    }

                    return $this->mediaService->storeForExecution(
                        execution: $execution,
                        part: null,
                        file: $file,
                        operator: $operator,
                        note: $request->validated('part_note'),
                        partId: $partId,
                        expectedExecutionId: $expectedExecutionId,
                        machineId: (int) $machine->id,
                        executionItemId: $executionItemId,
                        storedPath: $storedPath,
                        executionPartId: $executionPartId,
                    );
                },
            );
        } catch (\Throwable $exception) {
            if (is_string($storedPath) && $storedPath !== '') {
                $this->mediaService->cleanupFailedUpload($storedPath, (int) ($storedExecutionId ?? 0));
            }

            if ($exception instanceof ValidationException || $exception instanceof StalePmExecutionException) {
                $errors = $exception instanceof ValidationException
                    ? $exception->errors()
                    : ['execution_id' => [$exception->getMessage()]];
                $firstError = collect($errors)->flatten()->first();
                if (in_array($firstError, [
                    'PM untuk occurrence ini sudah diproses dan tidak dapat dimulai ulang.',
                    'Status execution PM tidak dikenali; proses dihentikan.',
                ], true)) {
                    $errors = ['media' => ['Media PM hanya dapat diunggah saat PM sedang dikerjakan.']];
                }

                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => collect($errors)->flatten()->first(),
                        'errors' => $errors,
                    ], 422);
                }

                return redirect()->route('pm-executor.show', $machine)->withErrors($errors);
            }

            throw $exception;
        }

        if ($request->expectsJson()) {
            if ($media->pm_execution_item_id !== null) {
                return response()->json([
                    'message' => 'Media PM berhasil diupload.',
                    'executionId' => (int) $media->pm_execution_id,
                    'executionItemId' => (int) $media->pm_execution_item_id,
                    'media' => $this->serializeExecutorMedia($media),
                ]);
            }

            if ($media->pm_execution_part_id !== null) {
                return response()->json([
                    'message' => 'Media PM berhasil diupload.',
                    'executionId' => (int) $media->pm_execution_id,
                    'executionPartId' => (int) $media->pm_execution_part_id,
                    'media' => $this->serializeExecutorMedia($media),
                ]);
            }

            return response()->json([
                'message' => 'Media PM berhasil diupload.',
                'media' => [
                    'id' => $media->id,
                    'file_name' => $media->file_name,
                    'file_type' => $media->file_type,
                    'file_size' => (int) $media->file_size,
                    'url' => Storage::disk('public')->url($media->file_path),
                ],
            ]);
        }

        return redirect()->route('pm-executor.show', $machine)->with('flash_success', 'Media PM berhasil diupload.');
    }

    public function deleteMedia(Request $request, Machine $machine, PmExecutionMedia $media): RedirectResponse|JsonResponse
    {
        $media->loadMissing('execution');
        if ((int) $media->pm_execution_id <= 0 || (int) $media->execution?->machine_id !== (int) $machine->id) {
            abort(404);
        }

        $rawExecutionId = $request->input('execution_id');
        if ($rawExecutionId !== null && (! is_scalar($rawExecutionId) || filter_var($rawExecutionId, FILTER_VALIDATE_INT) === false)) {
            throw ValidationException::withMessages(['execution_id' => 'Identitas execution tidak valid.']);
        }
        $expectedExecutionId = $rawExecutionId !== null ? (int) $rawExecutionId : null;
        $pathsToCleanup = [];

        try {
            $this->pmExecutionService->withCanonicalInProgressExecution(
                $machine,
                $expectedExecutionId,
                function ($execution) use ($media, $expectedExecutionId, &$pathsToCleanup): void {
                    if ($execution->hasV2Definition() && $expectedExecutionId === null) {
                        throw ValidationException::withMessages([
                            'execution_id' => 'Identitas execution wajib dikirim untuk media PM V2.',
                        ]);
                    }

                    if ((int) $media->pm_execution_id !== (int) $execution->id) {
                        throw ValidationException::withMessages([
                            'execution_id' => 'Media bukan milik execution canonical yang sedang dikerjakan.',
                        ]);
                    }

                    $pathsToCleanup = $this->mediaService->deleteMedia(
                        $media,
                        expectedExecutionId: $expectedExecutionId,
                        machineId: (int) $execution->machine_id,
                        deferCleanup: true,
                    );
                },
            );
        } catch (\Throwable $exception) {
            if ($exception instanceof ValidationException || $exception instanceof StalePmExecutionException) {
                $errors = $exception instanceof ValidationException
                    ? $exception->errors()
                    : ['execution_id' => [$exception->getMessage()]];
                $errorMessage = collect($errors)->flatten()->first() ?? 'Media PM tidak dapat dihapus.';
                if (in_array($errorMessage, [
                    'PM untuk occurrence ini sudah diproses dan tidak dapat dimulai ulang.',
                    'Status execution PM tidak dikenali; proses dihentikan.',
                ], true)) {
                    $errorMessage = 'Media PM hanya dapat dihapus saat PM sedang dikerjakan.';
                    $errors = ['media' => [$errorMessage]];
                }

                if ($request->expectsJson()) {
                    return response()->json(['message' => $errorMessage, 'errors' => $errors], 422);
                }

                return redirect()->route('pm-executor.show', $machine)->with('flash_error', $errorMessage);
            }

            throw $exception;
        }

        // File hanya dibersihkan setelah wrapper mengembalikan sukses (commit outer selesai).
        $this->mediaService->cleanupDeletedMediaFiles($pathsToCleanup, (int) $media->pm_execution_id, (int) $media->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Media PM berhasil dihapus.']);
        }

        return redirect()->route('pm-executor.show', $machine)->with('flash_success', 'Media PM berhasil dihapus.');
    }

    /**
     * Kontrak props preview sebelum Start. Tidak ada execution yang dibuat;
     * ringkasan Part berasal dari definisi master yang belum dibekukan. Preview
     * selalu menuju kontrak contextual V2 karena Start wajib membekukan snapshot.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function previewProps(Machine $machine, array $context): array
    {
        $machine->loadMissing('location');

        $hasContextual = $this->previewHasContextual($context);

        return [
            'mode' => 'preview',
            'executionContract' => $hasContextual ? 'contextual_v2' : 'non_contextual_v2',
            'definitionSource' => 'master_preview',
            'hasContextual' => $hasContextual,
            'machine' => [
                'code' => (string) $machine->machine_code,
                'name' => (string) $machine->machine_name,
                'location' => (string) ($machine->location?->location_name ?? '-'),
                'is_active' => (bool) $machine->is_active,
            ],
            'identity' => $context['identity'],
            'checksheet' => [
                'code' => $context['checksheet_code'],
                'name' => $context['checksheet_name'],
            ],
            'scheduledDate' => $context['schedule_date']->scheduled_date?->toDateString(),
            'expectedOccurrenceId' => (int) $context['identity']['occurrence']['id'],
            'parts' => array_map(static fn (array $part): array => [
                'part_id' => $part['part_id'],
                'name' => $part['name'],
                'standard_count' => count($part['items']),
                'required_count' => count(array_filter(
                    $part['items'],
                    static fn (array $item): bool => (bool) $item['is_required'],
                )),
            ], $context['parts']),
            'execution' => null,
            'startUrl' => route('pm-executor.start', $machine),
            'draftUrl' => null,
            'submitUrl' => null,
            'uploadUrl' => route('pm-executor.media.upload', $machine),
            'mediaDeleteUrlTemplate' => route('pm-executor.media.destroy', [$machine, '__MEDIA_ID__']),
            'returnUrl' => route('machines.show', $machine),
            'showUrl' => route('pm-executor.show', $machine),
            'flash' => $this->executorFlash(),
        ];
    }

    /**
     * Flag turunan berbasis data snapshot: true hanya apabila execution V2
     * memiliki minimal satu item contextual beku. Numeric non-contextual V2
     * (tanpa item contextual) tetap false.
     */
    private function executionHasContextual(PmExecution $execution): bool
    {
        if (! $execution->hasV2Definition()) {
            return false;
        }

        $execution->loadMissing('items');

        return $execution->items->contains(
            fn (PmExecutionItem $item): bool => $item->isFrozenContextual()
        );
    }

    /**
     * Flag preview berdasarkan definisi master yang sama dengan yang
     * diproyeksikan service; tidak ada query tambahan atau hardcode.
     *
     * @param  array<string, mixed>  $context
     */
    private function previewHasContextual(array $context): bool
    {
        foreach ($context['parts'] as $part) {
            foreach ($part['items'] as $item) {
                if (($item['selection_mode'] ?? null) === 'contextual') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Kontrak props untuk execution yang sudah dimulai. Sumber definisi dibaca
     * dari discriminator kontrak execution: snapshot beku (contextual V2 maupun
     * numeric non-contextual) atau mekanisme legacy tanpa snapshot.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function executionProps(Machine $machine, array $context): array
    {
        return $context['execution']->hasV2Definition()
            ? $this->frozenV2ExecutionProps($machine, $context['execution'], $context)
            : $this->legacyExecutionProps($machine, $context);
    }

    /**
     * Kontrak props execution contextual V2 beku. Frontend hanya membaca snapshot
     * yang sudah diproyeksikan service; tidak ada fallback ke master checksheet.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function frozenV2ExecutionProps(Machine $machine, PmExecution $execution, array $context): array
    {
        $machine->loadMissing('location');
        $hasContextual = $this->executionHasContextual($execution);

        return [
            'mode' => 'execution',
            'executionContract' => $hasContextual ? 'contextual_v2' : 'non_contextual_v2',
            'hasContextual' => $hasContextual,
            'definitionSource' => 'frozen_snapshot',
            'machine' => [
                'code' => (string) $machine->machine_code,
                'name' => (string) $machine->machine_name,
                'location' => (string) ($machine->location?->location_name ?? '-'),
                'is_active' => (bool) $machine->is_active,
            ],
            'identity' => $context['identity'],
            'checksheet' => [
                'code' => $context['checksheet_code'],
                'name' => $context['checksheet_name'],
            ],
            'scheduledDate' => $context['schedule_date']->scheduled_date?->toDateString(),
            'expectedOccurrenceId' => (int) $context['schedule_date']->id,
            'execution' => [
                'id' => (int) $execution->id,
                'revision' => (int) $execution->revision,
                'status' => (string) $execution->status,
                'operatorName' => $execution->operator_name_snapshot,
            ],
            'parts' => $this->frozenPartProps($context),
            'unassignedMedia' => $this->unassignedMediaProps($context),
            'startUrl' => null,
            'draftUrl' => route('pm-executor.draft', $machine),
            'submitUrl' => route('pm-executor.submit', $machine),
            'uploadUrl' => route('pm-executor.media.upload', $machine),
            'mediaDeleteUrlTemplate' => route('pm-executor.media.destroy', [$machine, '__MEDIA_ID__']),
            'returnUrl' => route('machines.show', $machine),
            'showUrl' => route('pm-executor.show', $machine),
            'flash' => $this->executorFlash(),
        ];
    }

    /**
     * Kontrak props execution legacy. Definisi memakai snapshot beku bila
     * tersedia, atau mekanisme legacy existing bila belum ada snapshot.
     * Catatan Standard tidak ditawarkan karena kontrak penyimpanan legacy
     * tidak mendukungnya; media tetap terikat pada Part penyimpanannya.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function legacyExecutionProps(Machine $machine, array $context): array
    {
        $machine->loadMissing('location');
        $execution = $context['execution'];

        return [
            'mode' => 'execution',
            'executionContract' => 'legacy',
            'hasContextual' => false,
            'definitionSource' => $execution->definition_snapshot_at !== null ? 'frozen_snapshot' : 'legacy_existing',
            'machine' => [
                'code' => (string) $machine->machine_code,
                'name' => (string) $machine->machine_name,
                'location' => (string) ($machine->location?->location_name ?? '-'),
                'is_active' => (bool) $machine->is_active,
            ],
            'identity' => $context['identity'],
            'checksheet' => [
                'code' => $context['checksheet_code'],
                'name' => $context['checksheet_name'],
            ],
            'scheduledDate' => $context['schedule_date']->scheduled_date?->toDateString(),
            'expectedOccurrenceId' => (int) $context['schedule_date']->id,
            'execution' => [
                'id' => (int) $execution->id,
                'revision' => (int) $execution->revision,
                'status' => (string) $execution->status,
                'operatorName' => $execution->operator_name_snapshot,
            ],
            'parts' => $this->legacyPartProps($context),
            'unassignedMedia' => [],
            'startUrl' => null,
            'draftUrl' => route('pm-executor.draft', $machine),
            'submitUrl' => route('pm-executor.submit', $machine),
            'uploadUrl' => route('pm-executor.media.upload', $machine),
            'mediaDeleteUrlTemplate' => route('pm-executor.media.destroy', [$machine, '__MEDIA_ID__']),
            'returnUrl' => route('machines.show', $machine),
            'showUrl' => route('pm-executor.show', $machine),
            'flash' => $this->executorFlash(),
        ];
    }

    /**
     * Proyeksi Part untuk execution beku; id Standard adalah id baris snapshot yang
     * stabil sehingga payload jawaban dan media tidak pernah menebak identitas.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    private function frozenPartProps(array $context): array
    {
        return array_map(function (array $part) use ($context): array {
            $partMedia = ($part['execution_part_id'] ?? null) !== null
                ? ($context['media_by_execution_part'][$part['execution_part_id']] ?? [])
                : ($context['historical_media_by_part'][$part['part_id']] ?? []);

            return [
                'id' => $part['part_id'],
                'key' => $part['note_key'],
                'executionPartId' => $part['execution_part_id'] ?? null,
                'name' => $part['name'],
                'description' => data_get($part['items'][0]['definition'] ?? [], 'part.description'),
                'note' => $part['note'],
                'standards' => array_map(fn (array $standard): array => [
                    'id' => (int) $standard['key'],
                    'name' => $standard['name'],
                    'description' => data_get($standard['definition'] ?? [], 'standard.description'),
                    'inputType' => $standard['input_type'],
                    'selectionMode' => $standard['selection_mode'],
                    'required' => (bool) $standard['is_required'],
                    'actionOptions' => $standard['action_options'],
                    'selectedActions' => $standard['selected_action_values'] ?? [],
                    'actionValue' => $standard['action_value'],
                    'numberValue' => $standard['number_value'],
                    'targetValue' => $standard['target_value'],
                    'minValue' => $standard['min_value'],
                    'maxValue' => $standard['max_value'],
                    'unit' => $standard['unit'],
                    'warningMessage' => $standard['warning_message'],
                    'isWarning' => (bool) $standard['is_warning'],
                    'standardNote' => $standard['standard_note'] ?? null,
                    'standardNoteSupported' => true,
                    'contextual' => $standard['contextual'],
                    'media' => collect($context['media_by_item'][$standard['key']] ?? [])
                        ->map(fn (PmExecutionMedia $media): array => $this->serializeExecutorMedia($media))
                        ->values()->all(),
                ], $part['items']),
                'historicalMedia' => collect($partMedia ?? [])
                    ->map(fn (PmExecutionMedia $media): array => $this->serializeExecutorMedia($media))
                    ->values()->all(),
            ];
        }, $context['parts']);
    }

    /**
     * Proyeksi Part untuk execution legacy. Standard note tidak diproyeksikan
     * (kontrak legacy tidak menyimpannya) dan media histori Part tetap memakai
     * hubungan penyimpanan aslinya tanpa membuat identitas Standard fiktif.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    private function legacyPartProps(array $context): array
    {
        return array_map(function (array $part) use ($context): array {
            $historicalMedia = collect($context['media_by_part'][$part['part_id']] ?? [])
                ->merge($context['historical_media_by_part'][$part['part_id']] ?? [])
                ->map(fn (PmExecutionMedia $media): array => $this->serializeExecutorMedia($media))
                ->values()->all();

            return [
                'id' => $part['part_id'],
                'key' => $part['note_key'],
                'name' => $part['name'],
                'description' => null,
                'note' => $part['note'],
                'standards' => array_map(fn (array $standard): array => [
                    'id' => (int) $standard['key'],
                    'name' => $standard['name'],
                    'description' => null,
                    'inputType' => $standard['input_type'],
                    'selectionMode' => $standard['selection_mode'],
                    'required' => (bool) $standard['is_required'],
                    'actionOptions' => $standard['action_options'],
                    'selectedActions' => $standard['selected_action_values'] ?? [],
                    'actionValue' => $standard['action_value'],
                    'numberValue' => $standard['number_value'],
                    'targetValue' => $standard['target_value'],
                    'minValue' => $standard['min_value'],
                    'maxValue' => $standard['max_value'],
                    'unit' => $standard['unit'],
                    'warningMessage' => $standard['warning_message'],
                    'isWarning' => (bool) ($standard['is_warning'] ?? false),
                    'standardNote' => null,
                    'standardNoteSupported' => false,
                    'contextual' => null,
                    'media' => collect($context['media_by_item'][$standard['key']] ?? [])
                        ->map(fn (PmExecutionMedia $media): array => $this->serializeExecutorMedia($media))
                        ->values()->all(),
                ], $part['items']),
                'historicalMedia' => $historicalMedia,
            ];
        }, $context['parts']);
    }

    /**
     * Media tanpa Part pada execution beku; execution legacy tidak menghasilkan
     * bucket ini karena service hanya memproyeksikannya untuk kontrak V2.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    private function unassignedMediaProps(array $context): array
    {
        return array_map(
            fn (PmExecutionMedia $media): array => [
                ...$this->serializeExecutorMedia($media),
                'partNameSnapshot' => $media->part_name_snapshot,
            ],
            $context['unassigned_media'],
        );
    }

    /**
     * @return array{id:int, fileName:string, fileType:string, fileSize:int, url:string}
     */
    private function serializeExecutorMedia(PmExecutionMedia $media): array
    {
        return [
            'id' => (int) $media->id,
            'fileName' => (string) $media->file_name,
            'fileType' => (string) $media->file_type,
            'fileSize' => (int) $media->file_size,
            'url' => Storage::disk('public')->url($media->file_path),
        ];
    }

    /** @return array{success:?string,error:?string} */
    private function executorFlash(): array
    {
        return [
            'success' => session('flash_success'),
            'error' => session('flash_error'),
        ];
    }

    private function executorV2Enabled(): bool
    {
        return (bool) config('pm.executor_v2_enabled', false);
    }
}
