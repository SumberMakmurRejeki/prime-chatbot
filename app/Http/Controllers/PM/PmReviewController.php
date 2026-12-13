<?php

namespace App\Http\Controllers\PM;

use App\Http\Controllers\Controller;
use App\Http\Requests\PM\ApprovePmExecutionRequest;
use App\Http\Requests\PM\UpdatePmReviewRequest;
use App\Models\PmExecution;
use App\Services\Auth\PrimeAuthService;
use App\Services\PM\PmReviewPresenter;
use App\Services\PM\PmReviewService;
use App\Services\PM\StalePmExecutionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Inertia\Support\Header;

class PmReviewController extends Controller
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
        protected PmReviewService $pmReviewService,
        protected PmReviewPresenter $pmReviewPresenter,
    ) {}

    public function index(Request $request): View|InertiaResponse
    {
        $useInertia = config('pm.review_v2_enabled');
        $sort = $request->query('sort');
        $location = $request->query('location');
        $filters = [
            'search' => trim($request->string('search')->toString()),
            'status' => trim($request->string('status')->toString()),
            'location_id' => $request->integer('location_id'),
            'start_date' => trim($request->string('start_date')->toString()),
            'end_date' => trim($request->string('end_date')->toString()),
            'location' => is_string($location) ? $location : '',
            'sort' => in_array($sort, ['scheduled_date', 'machine_code', 'machine_name', 'operator', 'submitted_at'], true) ? $sort : '',
            'direction' => $request->query('direction') === 'asc' ? 'asc' : 'desc',
        ];

        $data = $this->pmReviewService->list($filters, forInertia: $useInertia);

        if ($useInertia) {
            return $this->renderReview($request, 'Index', $this->pmReviewPresenter->index($data, $filters));
        }

        return view('pages.pm.review.index', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'executions' => $data['executions'],
            'locations' => $data['locations'],
            'machines' => $data['machines'],
            'parts' => $data['parts'],
            'pics' => $data['pics'],
            'filters' => $filters,
        ]);
    }

    public function show(Request $request, int $executionId): View|InertiaResponse
    {
        $execution = $this->pmReviewService->findOrFail($executionId);

        if (config('pm.review_v2_enabled') || $execution->hasV2Definition()) {
            return $this->renderReview($request, 'Show', $this->pmReviewPresenter->show($execution));
        }

        return view('pages.pm.review.show', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'execution' => $execution,
            'canDelete' => $this->pmReviewService->canDelete($execution),
        ]);
    }

    public function edit(Request $request, int $executionId): View|InertiaResponse|RedirectResponse
    {
        $execution = $this->pmReviewService->findOrFail($executionId);
        $useInertia = config('pm.review_v2_enabled') || $execution->hasV2Definition();
        if ($useInertia) {
            $execution = $this->pmReviewService->findForEdit($executionId);
        }

        if ($execution->status !== 'waiting_review') {
            return redirect()
                ->route('pm-review.show', $execution->id)
                ->with('flash_error', $execution->status === 'approved'
                    ? 'Hasil PM yang sudah approved tidak dapat diedit lagi.'
                    : 'Hanya hasil PM yang menunggu review yang dapat diedit.');
        }

        if ($useInertia) {
            return $this->renderReview($request, 'Edit', $this->pmReviewPresenter->edit($execution));
        }

        return view('pages.pm.review.edit', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            'execution' => $execution,
        ]);
    }

    public function update(UpdatePmReviewRequest $request, int $executionId): RedirectResponse
    {
        $execution = PmExecution::query()->findOrFail($executionId);

        try {
            $this->pmReviewService->update(
                request: $request,
                execution: $execution,
                admin: $this->primeAuth->authenticatedUser(),
                payload: $request->validated(),
                expectedRevision: (int) $request->validated('expected_revision'),
            );
        } catch (StalePmExecutionException $exception) {
            return $this->redirectStale($request, $exception);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('pm-review.show', $execution->id)
            ->with('flash_success', 'Koreksi hasil PM selesai.');
    }

    public function approve(ApprovePmExecutionRequest $request, int $executionId): RedirectResponse
    {
        $execution = PmExecution::query()->findOrFail($executionId);

        try {
            $this->pmReviewService->approve(
                request: $request,
                execution: $execution,
                admin: $this->primeAuth->authenticatedUser(),
                reviewNote: $request->validated('review_note'),
                expectedRevision: (int) $request->validated('expected_revision'),
            );
        } catch (StalePmExecutionException $exception) {
            return $this->redirectStale($request, $exception);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('pm-review.show', $execution->id)
            ->with('flash_success', 'PM berhasil di-approve.');
    }

    public function destroy(Request $request, int $executionId): RedirectResponse
    {
        $execution = PmExecution::query()->findOrFail($executionId);
        $result = $this->pmReviewService->delete($request, $execution);

        if (! $result['allowed']) {
            return redirect()
                ->route('pm-review.show', $execution->id)
                ->with('flash_error', $result['message']);
        }

        return redirect()
            ->route('pm-review.index')
            ->with('flash_success', $result['message']);
    }

    /** @param array<string, mixed> $props */
    private function renderReview(Request $request, string $page, array $props): InertiaResponse
    {
        return Inertia::render('PM/Review/'.$page, [
            ...$props,
            'manageAi' => Gate::allows('manage_ai'),
            'notificationEndpoints' => [
                'index' => route('admin-notifications.index'),
                'readAll' => route('admin-notifications.read-all'),
                'readTemplate' => route('admin-notifications.read', ['notificationId' => '__ID__']),
                'fallback' => route('pm-review.index'),
            ],
            'flash' => [
                'success' => $request->session()->get('flash_success'),
                'error' => $request->session()->get('flash_error'),
            ],
        ]);
    }

    private function redirectStale(Request $request, StalePmExecutionException $exception): RedirectResponse
    {
        $message = $exception->getMessage();
        $response = back()->with('flash_error', $message)->withInput();

        // Inertia membedakan kegagalan koreksi dari sukses melalui error validasi.
        return $request->headers->has(Header::INERTIA)
            ? $response->withErrors(['expected_revision' => $message])
            : $response;
    }
}
