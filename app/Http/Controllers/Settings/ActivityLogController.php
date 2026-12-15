<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ActivityLogIndexRequest;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\Auth\ActivityLogPresenter;
use App\Services\Auth\ActivityLogService;
use App\Services\Auth\PrimeAuthService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Riwayat Aktivitas Admin (TASK-19.03).
 *
 * List hanya mengirim summary allowlist; detail memuat before/after saat
 * dialog dibuka dan kegagalannya generik tanpa data. Authorization Admin
 * ditegakkan route middleware existing (`prime.role:admin`) dan pemeriksaan
 * ulang di sini untuk jalur JSON agar respons detail tidak pernah memakai
 * redirect HTML. Route detail sengaja di luar grup `prime.role:admin`
 * (middleware tersebut selalu redirect HTML) dan menegakkan Admin di
 * controller dengan audit access_denied yang sama.
 */
class ActivityLogController extends Controller
{
    public function __construct(
        protected ActivityLogPresenter $presenter,
        protected PrimeAuthService $primeAuth,
        protected ActivityLogService $activityLog,
    ) {}

    public function index(ActivityLogIndexRequest $request): InertiaResponse
    {
        $filters = $request->normalizedFilters();

        $query = UserActivityLog::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applyPeriod($query, $filters);
        $this->applyUserFilter($query, $filters['user_id']);
        $this->applyModuleFilter($query, $filters['module']);
        $this->applyOutcomeFilter($query, $filters['outcome']);
        $this->applySearch($query, $filters['search']);

        $page = $query->paginate(25)->withQueryString();

        // Satu batch untuk seluruh halaman: aktor existing dan objek
        // terdampak event pengguna dibaca dengan satu query kolom terbatas
        // id, name, dan role, sehingga proyeksi presenter tidak memicu
        // query per baris.
        $usersById = $this->usersByIdForLogs($page->items());

        return Inertia::render('Settings/ActivityLogs/Index', [
            // Kontrak beku bersama frontend: zona waktu bisnis selalu
            // Asia/Jakarta dan izin AI mengikuti permission existing.
            'activityTimeZone' => ActivityLogPresenter::ACTIVITY_TIME_ZONE,
            'manageAi' => (bool) ($request->user()?->can('manage_ai') ?? false),
            'activities' => [
                'data' => collect($page->items())
                    ->map(fn (UserActivityLog $log): array => $this->presenter->summary($log, $usersById))
                    ->all(),
                'current_page' => (int) $page->currentPage(),
                'last_page' => (int) $page->lastPage(),
                'per_page' => 25,
                'total' => (int) $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            'filters' => $filters,
            'filterOptions' => [
                'users' => $this->userOptions(),
                'modules' => ActivityLogPresenter::moduleOptions(),
            ],
        ]);
    }

    /**
     * Detail satu aktivitas sebagai JSON allowlist.
     *
     * Non-admin dan record tidak ditemukan memperoleh respons generik tanpa
     * field data, agar frontend fetch tidak mengikuti redirect HTML dan
     * keberadaan record tidak dibocorkan.
     */
    public function show(Request $request, int $activityLog): JsonResponse
    {
        if ($this->primeAuth->role($request) !== 'admin') {
            // Non-admin pada jalur JSON memperoleh 403 generik tanpa data,
            // dengan audit access_denied yang sama seperti middleware role
            // existing (tanpa membocorkan keberadaan record).
            $this->activityLog->log(
                request: $request,
                moduleName: 'authorization',
                action: 'access_denied',
                description: sprintf(
                    'Role %s ditolak pada rute %s.',
                    $this->primeAuth->role($request) ?? 'guest',
                    $request->route()?->getName() ?? 'settings-activity-logs.show',
                ),
            );

            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $log = UserActivityLog::query()->find($activityLog);

        if ($log === null) {
            return response()->json(['message' => 'Aktivitas tidak ditemukan.'], 404);
        }

        return response()->json($this->presenter->detail($log, $this->usersByIdForLogs([$log])));
    }

    /**
     * Batch akun existing untuk satu halaman/detail dengan satu query
     * kolom terbatas id, name, dan role. Akun yang sudah terhapus tidak
     * ada pada hasil, sehingga presenter menandainya deleted_account
     * tanpa snapshot historis.
     *
     * @param  array<int, UserActivityLog>  $logs
     * @return array<int, User>
     */
    private function usersByIdForLogs(array $logs): array
    {
        $ids = ActivityLogPresenter::collectUserIds($logs);

        if ($ids === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'role'])
            ->keyBy(fn (User $user): int => (int) $user->id)
            ->all();
    }

    /**
     * Saring rentang tanggal pada timestamp tersimpan.
     *
     * Tanggal filter adalah tanggal kalender Asia/Jakarta (WIB), sedangkan
     * timestamp tersimpan adalah string dinding timezone aplikasi hasil
     * binding Laravel/Eloquent. Laravel menulis nilai `now()` sebagai
     * string dinding timezone aplikasi ke kolom TIMESTAMP; MySQL
     * menafsirkan dan mengembalikan nilai itu dalam zona sesi koneksi,
     * sehingga string dinding yang dibandingkan query adalah representasi
     * nyata pada koneksi berjalan (tanpa asumsi internal UTC MySQL dan
     * tanpa mengubah konfigurasi global/sesi). Karena itu batas WIB
     * dikonversi menjadi instant, lalu diformat sebagai string dinding
     * timezone aplikasi sebelum di-bind. Rentang bersifat half-open
     * [start, next-day) agar pergantian hari/bulan/tahun tepat.
     *
     * @param  array{period: string, date_from: string, date_to: string, user_id: string, module: string, outcome: string, search: string}  $filters
     */
    private function applyPeriod(EloquentBuilder $query, array $filters): void
    {
        if ($filters['date_from'] !== '') {
            $query->where('created_at', '>=', $this->wibStartAsAppWallTime($filters['date_from']));
        }

        if ($filters['date_to'] !== '') {
            $query->where('created_at', '<', $this->wibNextDayStartAsAppWallTime($filters['date_to']));
        }
    }

    /**
     * Awal 00:00:00 WIB pada tanggal kalender yang diminta, dinyatakan
     * sebagai string dinding timezone aplikasi yang dipakai binding
     * Laravel. Contoh: 2026-12-15 00:00 WIB menjadi 2026-12-14 17:00:00
     * bila timezone aplikasi UTC.
     */
    private function wibStartAsAppWallTime(string $date): string
    {
        return Carbon::parse($date.' 00:00:00', ActivityLogPresenter::ACTIVITY_TIME_ZONE)
            ->setTimezone($this->appTimezone())
            ->format('Y-m-d H:i:s');
    }

    private function wibNextDayStartAsAppWallTime(string $date): string
    {
        // Penambahan hari dilakukan pada kalender WIB sebelum konversi,
        // sehingga batas akhir Desember berguling tepat ke 1 Januari WIB.
        return Carbon::parse($date.' 00:00:00', ActivityLogPresenter::ACTIVITY_TIME_ZONE)
            ->addDay()
            ->setTimezone($this->appTimezone())
            ->format('Y-m-d H:i:s');
    }

    /**
     * Timezone aplikasi terkonfigurasi untuk representasi timestamp
     * tersimpan. Nilai tidak valid jatuh ke UTC, sama seperti default
     * konfigurasi aplikasi.
     */
    private function appTimezone(): string
    {
        $timezone = config('app.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }

    /**
     * Filter aktor: ID existing, akun terhapus (actor user tanpa user_id),
     * tamu, atau sistem. Kategori khusus tidak pernah mengelompokkan tipe
     * aktor yang berbeda.
     */
    private function applyUserFilter(EloquentBuilder $query, string $userId): void
    {
        if ($userId === '') {
            return;
        }

        if ($userId === 'deleted') {
            $query->where('actor_type', 'user')->whereNull('user_id');

            return;
        }

        if ($userId === 'guest' || $userId === 'system') {
            $query->where('actor_type', $userId);

            return;
        }

        $query->where('actor_type', 'user')
            ->where('user_id', (int) $userId);
    }

    private function applyModuleFilter(EloquentBuilder $query, string $module): void
    {
        if ($module !== '') {
            $query->where('module_name', $module)->whereNot('module_name', 'unknown_module');
        }
    }

    private function applyOutcomeFilter(EloquentBuilder $query, string $outcome): void
    {
        if ($outcome !== '') {
            ActivityLogPresenter::applyOutcomeFilter($query, $outcome);
        }
    }

    /**
     * Pencarian hanya mencocokkan label aplikasi yang terdefinisi.
     *
     * Description dan JSON historis tidak pernah dicari sehingga secret
     * lama tidak dapat ditemukan melalui pencarian.
     */
    private function applySearch(EloquentBuilder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $pairs = ActivityLogPresenter::pairsMatchingSearch($search);

        $query->where(function (EloquentBuilder $inner) use ($pairs, $search): void {
            foreach ($pairs as [$moduleCode, $actionCode]) {
                $inner->orWhere(function (EloquentBuilder $pairQuery) use ($moduleCode, $actionCode): void {
                    $pairQuery->where('module_name', $moduleCode)->where('action', $actionCode);
                });
            }

            // Label outcome selalu digabungkan bersama pasangan label:
            // pencarian "Gagal" harus mencakup seluruh baris failed, bukan
            // hanya login_failed yang label aksinya ikut cocok.
            $hasOutcomeMatch = ActivityLogPresenter::applyOutcomeLabelSearch($inner, $search);

            // Bila tidak ada pasangan maupun label outcome yang cocok,
            // pencarian tidak boleh menghasilkan grup kosong yang cocok
            // dengan semua baris.
            if ($pairs === [] && ! $hasOutcomeMatch) {
                $inner->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Opsi pengguna dari akun existing (termasuk nonaktif).
     *
     * Title memakai nama akun existing dengan label role bisnis, sama
     * seperti kontrak identitas Pengaturan User. Nama kosong atau berisi
     * karakter kontrol jatuh ke label numerik aman, dan role di luar
     * allowlist tidak ditampilkan. Machine value tetap ID akun. Akun
     * terhapus, tamu, dan sistem tetap disediakan sebagai kategori khusus
     * oleh frontend.
     *
     * @return array<int, array{title: string, value: string}>
     */
    private function userOptions(): array
    {
        return User::query()
            ->orderBy('id')
            ->get(['id', 'name', 'role'])
            ->map(function (User $user): array {
                $name = trim((string) ($user->name ?? ''));
                $isSafeName = $name !== '' && preg_match('/\p{Cc}/u', $name) !== 1;
                $roleLabel = match ((string) ($user->role ?? '')) {
                    'admin' => 'Admin',
                    'operator' => 'Operator',
                    default => null,
                };
                $title = $isSafeName ? $name : 'Pengguna #'.(int) $user->id;

                return [
                    'title' => $roleLabel !== null ? $title.' · '.$roleLabel : $title,
                    'value' => (string) $user->id,
                ];
            })
            ->all();
    }
}
