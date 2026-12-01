<?php

namespace App\Http\Controllers\PM;

use App\Http\Controllers\Controller;
use App\Http\Requests\PM\StartPmExecutionRequest;
use App\Http\Requests\PM\StorePmExecutionRequest;
use App\Http\Requests\PM\UploadPmMediaRequest;
use App\Models\Machine;
use App\Models\PmExecutionMedia;
use App\Services\Auth\PrimeAuthService;
use App\Services\PM\PmExecutionMediaService;
use App\Services\PM\PmExecutionService;
use App\Services\PM\StalePmExecutionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PmExecutorController extends Controller
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
        protected PmExecutionService $pmExecutionService,
        protected PmExecutionMediaService $mediaService,
    ) {}

    public function show(Request $request, Machine $machine): View|RedirectResponse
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
            $context = $this->pmExecutionService->getExecutorContext($machine);
        } catch (ValidationException $exception) {
            return redirect()
                ->route('machines.show', $machine)
                ->with('flash_error', $exception->validator->errors()->first() ?: 'PM Executor belum siap.');
        }

        if ($context['execution']?->hasV2Definition()) {
            // Blade legacy tidak memiliki tampilan V2; jangan ekspos execution V2
            // bahkan ketika gate konfigurasi diaktifkan.
            return redirect()
                ->route('machines.show', $machine)
                ->with('flash_error', 'PM Executor V2 belum memiliki tampilan operasional.');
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
    public function start(StartPmExecutionRequest $request, Machine $machine): RedirectResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        $expectedOccurrenceId = $request->validated('expected_occurrence_id') !== null
            ? (int) $request->validated('expected_occurrence_id')
            : null;

        // Keberadaan expected_occurrence_id adalah sinyal start V2, bukan bukti
        // otorisasi; tolak sebelum service saat gate dinonaktifkan.
        if ($expectedOccurrenceId !== null && ! $this->executorV2Enabled()) {
            throw ValidationException::withMessages([
                'machine' => 'PM Executor V2 belum diaktifkan.',
            ]);
        }

        try {
            $this->pmExecutionService->startExecutionOnly(
                request: $request,
                machine: $machine,
                operator: $operator,
                expectedOccurrenceId: $expectedOccurrenceId,
            );
        } catch (StalePmExecutionException $exception) {
            return back()->with('flash_error', $exception->getMessage())->withInput();
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('pm-executor.show', $machine)
            ->with('flash_success', 'PM berhasil dimulai.');
    }

    public function saveDraft(StorePmExecutionRequest $request, Machine $machine): RedirectResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        try {
            $this->pmExecutionService->saveDraft(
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
            return back()->with('flash_error', $exception->getMessage())->withInput();
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('pm-executor.show', $machine)
            ->with('flash_success', 'Draft PM berhasil disimpan.');
    }

    public function submit(StorePmExecutionRequest $request, Machine $machine): RedirectResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        try {
            $this->pmExecutionService->submit(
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
            return back()->with('flash_error', $exception->getMessage())->withInput();
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('machines.show', $machine)
            ->with('flash_success', 'PM berhasil disubmit dan menunggu review admin.');
    }

    public function uploadMedia(UploadPmMediaRequest $request, Machine $machine): RedirectResponse|JsonResponse
    {
        $operator = $this->primeAuth->authenticatedUser();

        if (! $operator) {
            return redirect()->route('login');
        }

        $partId = $request->validated('part_id') !== null ? (int) $request->validated('part_id') : null;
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
                function ($execution) use ($request, $machine, $operator, $partId, $file, $expectedExecutionId, &$storedPath, &$storedExecutionId) {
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
                        storedPath: $storedPath,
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
            return response()->json([
                'message' => 'Media PM berhasil diupload.',
                'media' => [
                    'id' => $media->id,
                    'file_name' => $media->file_name,
                    'file_type' => $media->file_type,
                    'file_size' => (int) $media->file_size,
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

    private function executorV2Enabled(): bool
    {
        return (bool) config('pm.executor_v2_enabled', false);
    }
}
