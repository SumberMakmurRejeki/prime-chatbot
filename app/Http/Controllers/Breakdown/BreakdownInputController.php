<?php

namespace App\Http\Controllers\Breakdown;

use App\Http\Controllers\Controller;
use App\Http\Requests\Breakdown\StoreBreakdownRequest;
use App\Http\Requests\Breakdown\UploadBreakdownMediaRequest;
use App\Models\Location;
use App\Models\Machine;
use App\Models\PmChecksheetPart;
use App\Services\Auth\PrimeAuthService;
use App\Services\Breakdown\BreakdownMediaService;
use App\Services\Breakdown\BreakdownService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class BreakdownInputController extends Controller
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
        protected BreakdownService $breakdownService,
        protected BreakdownMediaService $breakdownMediaService,
    ) {}

    /**
     * Daftar mesin untuk picker Breakdown. Pencarian, filter, dan paginasi
     * dijalankan di server agar respons tidak mengirim seluruh katalog.
     */
    public function index(Request $request): InertiaResponse
    {
        $loadError = false;
        $loadErrorMessage = null;
        $queryParameters = [];
        $page = 1;
        $locations = collect();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'location_id' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', 'in:open,none'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $search = trim((string) ($filters['q'] ?? ''));
        $locationId = (int) ($filters['location_id'] ?? 0);
        $status = (string) ($filters['status'] ?? '');
        $page = (int) ($filters['page'] ?? 1);

        $queryParameters = array_filter([
            'q' => $search,
            'location_id' => $locationId > 0
                ? $locationId
                : null,
            'status' => $status,
        ], static fn ($value): bool => $value !== null && $value !== '');

        try {
            $query = Machine::query()
                ->with('location')
                ->withCount([
                    'breakdowns as breakdown_open_count' => fn (Builder $builder) => $builder->where('status', 'open'),
                ]);

            if ($search !== '') {
                $query->where(function (Builder $builder) use ($search): void {
                    $builder->where('machine_code', 'like', '%'.$search.'%')
                        ->orWhere('machine_name', 'like', '%'.$search.'%');
                });
            }

            if ($locationId > 0) {
                $query->where('location_id', $locationId);
            }

            if ($status === 'open') {
                $query->whereHas('breakdowns', fn (Builder $builder): Builder => $builder->where('status', 'open'));
            } elseif ($status === 'none') {
                $query->whereDoesntHave('breakdowns', fn (Builder $builder): Builder => $builder->where('status', 'open'));
            }

            $machines = $query->orderBy('machine_code')
                ->orderBy('id')
                ->paginate(10, ['id', 'machine_code', 'machine_name', 'location_id', 'is_active'], page: $page)
                ->appends($queryParameters);
            $locations = Location::query()
                ->orderBy('location_name')
                ->get(['id', 'location_name']);
        } catch (\Throwable $throwable) {
            report($throwable);
            $loadError = true;
            $loadErrorMessage = 'Data mesin belum dapat dimuat. Silakan coba lagi.';

            $machines = new LengthAwarePaginator(
                [],
                0,
                10,
                $page,
                ['path' => $request->url()],
            );
            $machines->appends($queryParameters);
            $locations = collect();
        }

        $machineRows = $machines->through(fn (Machine $machine): array => $this->machineRow($machine));

        return Inertia::render('Breakdown/MachinePicker', [
            'machines' => $machineRows->items(),
            'machinesPagination' => $machineRows->toArray(),
            'locations' => $locations->map(fn (Location $location): array => [
                'id' => (int) $location->id,
                'name' => (string) $location->location_name,
            ])->values()->all(),
            'loadError' => $loadError,
            'loadErrorMessage' => $loadErrorMessage,
            'flash' => [
                'success' => session('flash_success'),
                'error' => session('flash_error'),
            ],
        ]);
    }

    /**
     * Membungkus baris mesin agar paginator tidak kehilangan metadata saat
     * konversi koleksi menjadi array.
     *
     * @return array<string, mixed>
     */
    private function machineRow(Machine $machine): array
    {
        return [
            'id' => (int) $machine->id,
            'code' => (string) $machine->machine_code,
            'name' => (string) $machine->machine_name,
            'location' => (string) ($machine->location?->location_name ?? '-'),
            'locationId' => (int) ($machine->location_id ?? 0),
            'isActive' => (bool) $machine->is_active,
            'openCount' => (int) ($machine->breakdown_open_count ?? 0),
            'inputUrl' => route('machines.breakdown-input', $machine),
        ];
    }

    public function create(Request $request, Machine $machine): InertiaResponse|RedirectResponse
    {
        if (! $machine->is_active) {
            return redirect()
                ->route('machines.show', $machine)
                ->with('flash_error', 'Mesin nonaktif. Input breakdown baru tidak dapat dibuat.');
        }

        $machine->load('location');
        $context = $this->breakdownService->inputContext($machine);

        // Halaman Input Breakdown kini dirender Inertia/Vuetify. Controller tetap
        // memakai service, validasi, media, dan session media yang sama dengan
        // alur Blade agar perilaku bisnis existing tidak berubah.
        return Inertia::render('Breakdown/Create', [
            'machine' => [
                'code' => (string) $machine->machine_code,
                'name' => (string) $machine->machine_name,
                'location' => (string) ($machine->location?->location_name ?? '-'),
                'isActive' => (bool) $machine->is_active,
            ],
            'parts' => $context['parts']->map(fn (PmChecksheetPart $part): array => [
                'id' => (int) $part->id,
                'name' => (string) $part->part_name,
            ])->values()->all(),
            'tempMedia' => collect($request->session()->get($this->tempSessionKey($machine), []))
                ->map(fn (array $media): array => [
                    'id' => (string) ($media['id'] ?? ''),
                    'file_name' => (string) ($media['file_name'] ?? ''),
                    'file_type' => (string) ($media['file_type'] ?? ''),
                    'file_size' => (int) ($media['file_size'] ?? 0),
                ])->values()->all(),
            'storeUrl' => route('breakdown-input.store', $machine),
            'uploadUrl' => route('breakdown-media.upload'),
            'backUrl' => route('machines.show', $machine),
            'flash' => [
                'success' => session('flash_success'),
                'error' => session('flash_error'),
            ],
        ]);
    }

    public function store(StoreBreakdownRequest $request, Machine $machine): RedirectResponse
    {
        $actor = $this->primeAuth->authenticatedUser();

        if (! $actor) {
            return redirect()->route('login');
        }

        $sessionKey = $this->tempSessionKey($machine);
        $sessionMedia = (array) $request->session()->get($sessionKey, []);

        $chosenTempIds = collect((array) $request->validated('temp_media_ids', []));
        $selectedSessionMedia = collect($sessionMedia)
            ->filter(fn (array $row): bool => $chosenTempIds->contains((string) ($row['id'] ?? '')))
            ->values()
            ->all();

        try {
            $this->breakdownService->store(
                request: $request,
                machine: $machine,
                actor: $actor,
                payload: $request->validated(),
                temporaryMedia: $selectedSessionMedia,
                uploadedMedia: (array) $request->file('media', []),
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $request->session()->forget($sessionKey);

        return redirect()
            ->route('machines.show', $machine)
            ->with('flash_success', 'Laporan breakdown berhasil disimpan.');
    }

    public function uploadMedia(UploadBreakdownMediaRequest $request): JsonResponse
    {
        $machineCode = trim((string) $request->input('machine_code'));
        $machine = Machine::query()->where('machine_code', $machineCode)->firstOrFail();

        $file = $request->file('media_file');

        if (! $file) {
            throw ValidationException::withMessages([
                'media_file' => 'File media tidak ditemukan.',
            ]);
        }

        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'media_file' => 'Upload file tidak valid. Silakan pilih ulang file lalu coba lagi.',
            ]);
        }

        $stored = $this->breakdownMediaService->storeTemporary($file);
        $sessionKey = $this->tempSessionKey($machine);
        $tempMedia = (array) $request->session()->get($sessionKey, []);
        $tempMedia[] = $stored;
        $request->session()->put($sessionKey, $tempMedia);

        return response()->json([
            'message' => 'Media berhasil diupload.',
            'media' => $stored,
        ]);
    }

    public function deleteMedia(Request $request, string $mediaId): JsonResponse
    {
        $machineCode = trim((string) $request->input('machine_code'));
        $machine = Machine::query()->where('machine_code', $machineCode)->firstOrFail();

        $sessionKey = $this->tempSessionKey($machine);
        $tempMedia = (array) $request->session()->get($sessionKey, []);
        $this->breakdownMediaService->deleteTemporaryById($tempMedia, $mediaId);
        $request->session()->put($sessionKey, $tempMedia);

        return response()->json([
            'message' => 'Media berhasil dihapus.',
        ]);
    }

    protected function tempSessionKey(Machine $machine): string
    {
        return 'breakdown_temp_media_'.$machine->id;
    }
}
