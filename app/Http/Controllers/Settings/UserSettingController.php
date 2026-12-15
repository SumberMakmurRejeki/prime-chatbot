<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ResetUserSettingPasswordRequest;
use App\Http\Requests\Settings\StoreUserSettingRequest;
use App\Http\Requests\Settings\UpdateUserSettingRequest;
use App\Models\User;
use App\Services\Auth\PrimeAuthService;
use App\Services\Settings\UserSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

class UserSettingController extends Controller
{
    public function __construct(
        protected UserSettingService $userSettingService,
        protected PrimeAuthService $primeAuth,
    ) {}

    public function index(Request $request): InertiaResponse|JsonResponse
    {
        $search = trim($request->string('search')->toString());
        $role = $request->string('role')->toString();
        $status = $request->string('status')->toString();

        $loadingError = null;

        try {
            $users = $this->queryUsers($search, $role, $status);
        } catch (Throwable) {
            $users = User::query()->whereRaw('1 = 0')->paginate(10);
            $loadingError = 'Data user gagal dimuat. Silakan coba lagi.';
        }

        // Pemanggil JSON menerima paginator allowlist yang sama dengan
        // halaman Inertia; field di luar allowlist (mis. versi session
        // atau penanda akun sementara) tidak ikut keluar lewat branch ini.
        if ($request->expectsJson()) {
            return response()->json($this->allowlistedPaginator($users));
        }

        $editingUser = null;
        $resetPasswordUser = null;

        $modalAction = old('modal_action');

        if ($modalAction === 'edit' && old('user_id')) {
            $editingUser = User::query()->find(old('user_id'));
        }

        if ($modalAction === 'reset_password' && old('user_id')) {
            $resetPasswordUser = User::query()->find(old('user_id'));
        }

        return Inertia::render('Settings/Users/Index', [
            'actorName' => $this->primeAuth->name($request),
            'role' => $this->primeAuth->role($request),
            // Hanya pemegang izin yang sama dengan endpoint grant/revoke
            // existing yang boleh mengubah status Kelola AI; status tetap
            // terlihat oleh seluruh Admin yang membuka halaman ini.
            'canManageAi' => (bool) ($request->user()?->can('manage_ai') ?? false),
            'users' => $this->allowlistedPaginator($users),
            'filters' => [
                'search' => $search,
                'role' => $role,
                'status' => $status,
            ],
            'loadingError' => $loadingError,
            'modalState' => [
                'action' => $modalAction,
                'user_id' => old('user_id'),
            ],
            'editingUser' => $editingUser !== null ? $this->allowlistedUser($editingUser) : null,
            'resetPasswordUser' => $resetPasswordUser !== null ? $this->allowlistedUser($resetPasswordUser) : null,
        ]);
    }

    /**
     * Query daftar user dengan filter allowlist existing.
     *
     * Role dan status di luar allowlist diabaikan (bukan error) agar
     * perilaku halaman existing tidak berubah. Pencarian tetap memakai
     * query LIKE existing.
     */
    protected function queryUsers(string $search, string $role, string $status): object
    {
        return User::query()
            ->whereIn('role', ['admin', 'operator'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($subQuery) use ($search): void {
                    $subQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                });
            })
            ->when(in_array($role, ['admin', 'operator'], true), fn ($query) => $query->where('role', $role))
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate(10)
            ->withQueryString();
    }

    /**
     * Proyeksikan satu user menjadi field allowlist halaman.
     *
     * Credential seperti password hash dan remember token tidak pernah
     * masuk props, meskipun model user menyimpannya.
     *
     * @return array{id: int, name: string, username: string, role: string, is_active: bool, manage_ai: bool, last_login_at: string|null}
     */
    protected function allowlistedUser(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'username' => (string) $user->username,
            'role' => (string) $user->role,
            'is_active' => (bool) $user->is_active,
            'manage_ai' => $user->role === 'admin' && $user->manage_ai,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }

    /**
     * Proyeksikan paginator Laravel menjadi array allowlist sesuai kontrak
     * halaman: data, current_page, last_page, per_page, total, from, to.
     *
     * @return array{data: array<int, array{id: int, name: string, username: string, role: string, is_active: bool, manage_ai: bool, last_login_at: string|null}>, current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null}
     */
    protected function allowlistedPaginator(object $paginator): array
    {
        return [
            'data' => collect($paginator->items())->map(fn (User $user): array => $this->allowlistedUser($user))->all(),
            'current_page' => (int) $paginator->currentPage(),
            'last_page' => (int) $paginator->lastPage(),
            'per_page' => (int) $paginator->perPage(),
            'total' => (int) $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    public function store(StoreUserSettingRequest $request): JsonResponse
    {
        if (! $request->expectsJson()) {
            return response()->json(['message' => 'Pembuatan akun memerlukan JavaScript.'], 406)
                ->header('Cache-Control', 'no-store');
        }

        $result = $this->userSettingService->create($request, $request->validated());

        return response()->json($result, 201)->header('Cache-Control', 'no-store');
    }

    public function update(UpdateUserSettingRequest $request, int $userId): RedirectResponse
    {
        $result = $this->userSettingService->update($request, $userId, $request->validated());

        if (! $result['found']) {
            return redirect()->route('settings-users.index')->with('flash_error', 'User tidak ditemukan.');
        }

        // Cabut kapabilitas sendiri melalui Pengaturan User mengikuti
        // alur endpoint revoke existing: sesi aktor diakhiri dan pengguna
        // diarahkan ke login, bukan kembali ke daftar user.
        if ($result['self_revoked'] ?? false) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        return redirect()
            ->route('settings-users.index')
            ->with('flash_success', 'Data user berhasil diperbarui.');
    }

    public function resetPassword(ResetUserSettingPasswordRequest $request, int $userId): JsonResponse
    {
        // Password sementara hanya boleh keluar melalui response JSON
        // no-store; request non-JSON ditolak sebelum reset diterbitkan.
        if (! $request->expectsJson()) {
            return response()->json(['message' => 'Reset password memerlukan JavaScript.'], 406)
                ->header('Cache-Control', 'no-store');
        }

        $result = $this->userSettingService->resetPassword($request, $userId, $request->validated());

        if (! $result['found']) {
            return response()->json(['message' => 'User tidak ditemukan.'], 404)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'temporary_password' => $result['temporary_password'],
            'expires_at' => $result['expires_at'],
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function deactivate(Request $request, int $userId): RedirectResponse
    {
        $result = $this->userSettingService->deactivate($request, $userId);

        if (! $result['found']) {
            return redirect()->route('settings-users.index')->with('flash_error', 'User tidak ditemukan.');
        }

        return redirect()
            ->route('settings-users.index')
            ->with('flash_success', 'User berhasil dinonaktifkan.');
    }

    public function activate(Request $request, int $userId): RedirectResponse
    {
        $result = $this->userSettingService->activate($request, $userId);

        if (! $result['found']) {
            return redirect()->route('settings-users.index')->with('flash_error', 'User tidak ditemukan.');
        }

        return redirect()
            ->route('settings-users.index')
            ->with('flash_success', 'User berhasil diaktifkan.');
    }

    public function destroy(Request $request, int $userId): RedirectResponse
    {
        try {
            $result = $this->userSettingService->delete($request, $userId);
        } catch (ValidationException $exception) {
            // Penolakan hapus akun (mis. masih memiliki riwayat percakapan Assistant)
            // dikembalikan sebagai pesan validasi yang aman, bukan error server.
            return redirect()
                ->route('settings-users.index')
                ->withErrors($exception->errors());
        }

        if (! $result['found']) {
            return redirect()->route('settings-users.index')->with('flash_error', 'User tidak ditemukan.');
        }

        return redirect()
            ->route('settings-users.index')
            ->with('flash_success', 'User berhasil dihapus.');
    }
}
