<?php

namespace App\Http\Controllers\Media;

use App\Http\Controllers\Controller;
use App\Models\BreakdownMedia;
use App\Models\Machine;
use App\Models\PmExecution;
use App\Models\PmExecutionMedia;
use App\Models\User;
use App\Services\Auth\PrimeAuthService;
use App\Services\PM\PmExecutionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Preview media privat melalui endpoint terautentikasi.
 *
 * Controller ini adalah satu-satunya jalur penyajian file media baru di disk
 * privat. Setiap request wajib melalui pemeriksaan sesi PRIME dan izin
 * terhadap resource pemilik media, sehingga URL media tidak lagi berfungsi
 * sebagai bearer capability yang dapat dipakai tanpa sesi.
 *
 * Kontrak izin mengikuti kontrak baca existing:
 *
 * - PM: Admin dapat mempreview seluruh media PM sesuai PM Review. Operator
 *   dapat membaca media execution miliknya setelah Submit; untuk execution
 *   historis tanpa pemilik, resolver kanonis existing tetap digunakan.
 * - Breakdown persisten: satu-satunya reader preview existing adalah
 *   Breakdown Review admin-only, sehingga hanya Admin yang berhak.
 *   Media temp sebelum breakdown terbentuk hanya berupa metadata sesi
 *   tanpa URL preview dan bukan record `BreakdownMedia`.
 * - Guest dan role lain selalu ditolak.
 */
class PrivateMediaPreviewController extends Controller
{
    public function __construct(
        protected PrimeAuthService $primeAuth,
        protected PmExecutionService $pmExecutionService,
    ) {}

    /**
     * Sajikan media PM bagi Admin atau Operator yang berhak atas execution.
     */
    public function showPmMedia(Request $request, PmExecutionMedia $media): BinaryFileResponse
    {
        $user = $this->authorizedUser($request);
        $execution = $media->execution()->first();

        if ($execution === null || ! $this->canAccessPmMedia($user, $execution)) {
            abort(403);
        }

        return $this->serve($media->file_path);
    }

    /**
     * Sajikan satu media breakdown persisten hanya untuk Admin, mengikuti
     * satu-satunya reader preview existing yaitu Breakdown Review. Media
     * yang parent Breakdown-nya sudah dihapus (soft-deleted) atau tidak
     * tersedia valid tidak disajikan, sama seperti execution PM yang
     * sudah terhapus; relationship `breakdown()` tidak memakai
     * withTrashed(), sehingga parent yang terhapus terbaca sebagai null.
     */
    public function showBreakdownMedia(Request $request, BreakdownMedia $media): BinaryFileResponse
    {
        $user = $this->authorizedUser($request);
        $parent = $media->breakdown()->first();

        if ($parent === null || ! $this->canAccessBreakdownMedia($user)) {
            abort(403);
        }

        return $this->serve($media->file_path);
    }

    /**
     * Pengguna terautentikasi PRIME; guest dan sesi tanpa akun ditolak.
     */
    protected function authorizedUser(Request $request): User
    {
        $user = $this->primeAuth->authenticatedUser();

        if ($user === null) {
            abort(403);
        }

        return $user;
    }

    /**
     * Hak baca Operator tidak berakhir ketika execution miliknya disubmit.
     * Execution historis tanpa pemilik memakai resolver kanonis existing.
     */
    protected function canAccessPmMedia(User $user, PmExecution $execution): bool
    {
        if ($user->role === 'admin') {
            return true;
        }

        if ($user->role !== 'operator' || $execution->trashed()) {
            return false;
        }

        if ($execution->operator_id !== null) {
            return (int) $execution->operator_id === (int) $user->id;
        }

        $machine = $execution->machine()->first();

        if (! $machine instanceof Machine) {
            return false;
        }

        try {
            $context = $this->pmExecutionService->getExecutorContext($machine);
        } catch (ValidationException) {
            return false;
        }

        $canonicalExecution = $context['execution'] ?? null;

        return $canonicalExecution instanceof PmExecution
            && ! $canonicalExecution->trashed()
            && (int) $canonicalExecution->id === (int) $execution->id;
    }

    /**
     * Satu-satunya reader preview breakdown persisten existing adalah
     * Breakdown Review admin-only. Operator yang membuat breakdown tidak
     * memperoleh hak preview persisten dari kontrak existing.
     */
    protected function canAccessBreakdownMedia(User $user): bool
    {
        return $user->role === 'admin';
    }

    /**
     * Sajikan file historis maupun baru hanya setelah izin resource diperiksa.
     */
    protected function serve(string $path): BinaryFileResponse
    {
        if ($path === '') {
            abort(404);
        }

        $disk = Storage::disk('public')->exists($path) ? 'public' : 'local';

        if (! Storage::disk($disk)->exists($path)) {
            abort(404);
        }

        // response()->file menghasilkan BinaryFileResponse sehingga header
        // Range untuk seeking video tetap didukung oleh Symfony.
        return response()->file(Storage::disk($disk)->path($path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }
}
