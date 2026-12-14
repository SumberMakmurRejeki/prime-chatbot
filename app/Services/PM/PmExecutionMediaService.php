<?php

namespace App\Services\PM;

use App\Models\PmChecksheetPart;
use App\Models\PmExecution;
use App\Models\PmExecutionMedia;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PmExecutionMediaService
{
    /**
     * Allowlist MIME untuk media V2; jalur legacy tetap memakai kebijakan lama.
     *
     * @var array<int, string>
     */
    private const V2_MEDIA_MIME_ALLOWLIST = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'video/mp4',
        'video/webm',
        'video/quicktime',
    ];

    /**
     * Allowlist MIME untuk seluruh media baru; jalur V2 memakai allowlist yang
     * lebih sempit di atas. GIF lama dan format video lama tetap diterima agar
     * kontrak kompatibilitas historis tidak berubah.
     *
     * @var array<int, string>
     */
    private const MEDIA_MIME_ALLOWLIST = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'video/mp4',
        'video/webm',
        'video/quicktime',
        'video/x-msvideo',
        'video/x-matroska',
    ];

    /**
     * Disk penyimpanan media baru. File baru selalu masuk disk privat
     * (`local`) agar tidak dapat diakses langsung; file historis yang masih
     * berada di disk publik tetap dibaca dan dihapus dari disk asalnya.
     */
    public const PRIVATE_DISK = 'local';

    /**
     * Disk tempat file path berada. Path yang ada di disk publik adalah file
     * historis sebelum hardening dan harus tetap terbaca/dihapus dari sana;
     * path lain dianggap berada di disk privat.
     */
    public static function diskForPath(string $path): string
    {
        return Storage::disk('public')->exists($path) ? 'public' : self::PRIVATE_DISK;
    }

    /**
     * Menyimpan media untuk execution canonical dan memvalidasi identitas V2.
     *
     * @param  string|null  $storedPath  Path hasil storage; diisi agar pemanggil
     *                                   dapat membersihkan file bila transaksi luar gagal commit.
     *
     * @throws ValidationException
     */
    public function storeForExecution(
        PmExecution $execution,
        ?PmChecksheetPart $part,
        UploadedFile $file,
        ?User $operator,
        ?string $note = null,
        ?int $partId = null,
        ?int $expectedExecutionId = null,
        ?int $machineId = null,
        ?int $executionItemId = null,
        ?string &$storedPath = null,
        ?int $executionPartId = null,
    ): PmExecutionMedia {
        // Path harus berasal dari operasi ini; jangan mempercayai nilai lama
        // dari pemanggil saat membersihkan kegagalan.
        $storedPath = null;

        $mimeType = (string) $file->getMimeType();
        $fileType = null;
        $maxSize = null;

        if (str_starts_with($mimeType, 'image/')) {
            $fileType = 'photo';
            $maxSize = 5 * 1024 * 1024;
        } elseif (str_starts_with($mimeType, 'video/')) {
            $fileType = 'video';
            $maxSize = 50 * 1024 * 1024;
        }

        $fileSize = (int) $file->getSize();

        if ($fileType !== null && $fileSize > $maxSize) {
            throw ValidationException::withMessages([
                'media_files' => $fileType === 'photo'
                    ? 'Ukuran foto maksimal 5 MB.'
                    : 'Ukuran video maksimal 50 MB.',
            ]);
        }

        try {
            return DB::transaction(function () use ($execution, $part, $partId, $file, $operator, $note, $fileType, $mimeType, $fileSize, $expectedExecutionId, $machineId, $executionItemId, $executionPartId, &$storedPath): PmExecutionMedia {
                // Kunci execution lebih dahulu agar upload stale tidak mendahului submit.
                $lockedExecution = PmExecution::query()
                    ->lockForUpdate()
                    ->findOrFail($execution->id);

                // Identitas V2 wajib cocok dengan execution yang terkunci; request lama
                // tidak boleh menempelkan media ke execution berikutnya.
                if (($expectedExecutionId !== null && (int) $lockedExecution->id !== $expectedExecutionId)
                    || ($machineId !== null && (int) $lockedExecution->machine_id !== $machineId)
                    || ($lockedExecution->hasV2Definition() && ($expectedExecutionId === null
                        || $expectedExecutionId !== (int) $lockedExecution->id))) {
                    throw ValidationException::withMessages([
                        'execution_id' => 'Identitas execution media tidak sesuai.',
                    ]);
                }

                if ($lockedExecution->status !== 'in_progress') {
                    throw ValidationException::withMessages([
                        'media_files' => 'Media PM hanya dapat diunggah saat PM sedang dikerjakan.',
                    ]);
                }

                $persistedExecutionItemId = null;

                $persistedExecutionPartId = null;

                if ($lockedExecution->usesPartDocumentation()) {
                    if ($executionPartId === null || $executionItemId !== null || $partId !== null || $part !== null) {
                        throw ValidationException::withMessages([
                            'execution_part_id' => 'Pilih bagian mesin yang sesuai.',
                        ]);
                    }

                    $frozenPart = $lockedExecution->parts()->whereKey($executionPartId)->first();
                    if ($frozenPart === null) {
                        throw ValidationException::withMessages([
                            'execution_part_id' => 'Bagian mesin tidak sesuai dengan pemeriksaan ini.',
                        ]);
                    }

                    if (! in_array($mimeType, self::V2_MEDIA_MIME_ALLOWLIST, true)) {
                        throw ValidationException::withMessages([
                            'media_file' => 'Format media tidak didukung. Gunakan foto JPG, PNG, WebP atau video MP4, WebM, MOV.',
                        ]);
                    }

                    $persistedExecutionPartId = (int) $frozenPart->id;
                    $requestedPartId = null;
                    $partNameSnapshot = (string) $frozenPart->part_name_snapshot;
                } elseif ($executionPartId !== null) {
                    throw ValidationException::withMessages([
                        'execution_part_id' => 'Bagian mesin tidak sesuai dengan pemeriksaan ini.',
                    ]);
                } elseif ($lockedExecution->hasV2Definition()) {
                    if ($executionItemId === null) {
                        throw ValidationException::withMessages([
                            'execution_item_id' => 'Item pemeriksaan wajib dikirim untuk media PM V2.',
                        ]);
                    }

                    $frozenItem = $lockedExecution->items()
                        ->whereKey($executionItemId)
                        ->first();

                    if (! $frozenItem?->hasV2Definition()) {
                        throw ValidationException::withMessages([
                            'execution_item_id' => 'Standard media tidak sesuai dengan pemeriksaan ini.',
                        ]);
                    }

                    if (! in_array($mimeType, self::V2_MEDIA_MIME_ALLOWLIST, true)) {
                        throw ValidationException::withMessages([
                            'media_file' => 'Format media tidak didukung. Gunakan foto JPG, PNG, WebP atau video MP4, WebM, MOV.',
                        ]);
                    }

                    $persistedExecutionItemId = (int) $frozenItem->id;
                    $requestedPartId = $frozenItem->pm_checksheet_part_id !== null
                        ? (int) $frozenItem->pm_checksheet_part_id
                        : null;
                    $partNameSnapshot = (string) $frozenItem->part_name_snapshot;
                } else {
                    if ($fileType === null || ! in_array($mimeType, self::MEDIA_MIME_ALLOWLIST, true)) {
                        throw ValidationException::withMessages([
                            'media_files' => 'File harus berupa foto atau video.',
                        ]);
                    }

                    // Part harus berasal dari checksheet occurrence; client item id
                    // pada execution legacy sengaja diabaikan.
                    $requestedPartId = $partId ?? $part?->id;
                    $partNameSnapshot = null;
                    if ($requestedPartId) {
                        $lockedExecution->loadMissing('scheduleDate.schedule.checksheetMachine');
                        $checksheetMachineId = $lockedExecution->scheduleDate?->schedule?->pm_checksheet_machine_id;
                        $resolvedPart = PmChecksheetPart::query()
                            ->whereKey($requestedPartId)
                            ->where('pm_checksheet_machine_id', $checksheetMachineId)
                            ->first();

                        if (! $resolvedPart) {
                            throw ValidationException::withMessages([
                                'part_id' => 'Part media tidak sesuai dengan checksheet occurrence PM.',
                            ]);
                        }
                        $partNameSnapshot = $resolvedPart->part_name;
                    }
                }

                // Media baru disimpan di disk privat agar tidak dapat diakses langsung
                // melalui URL publik; preview memakai endpoint terautentikasi.
                $storedPath = $file->store('pm-execution-media', self::PRIVATE_DISK);
                if (! is_string($storedPath) || $storedPath === '') {
                    $storedPath = null;
                    throw ValidationException::withMessages([
                        'media_file' => 'File media gagal disimpan.',
                    ]);
                }

                return PmExecutionMedia::query()->create([
                    'pm_execution_id' => $lockedExecution->id,
                    'pm_execution_item_id' => $persistedExecutionItemId,
                    'pm_execution_part_id' => $persistedExecutionPartId,
                    'pm_checksheet_part_id' => $requestedPartId,
                    'part_name_snapshot' => $partNameSnapshot,
                    'file_type' => $fileType,
                    'file_path' => $storedPath,
                    'original_file_path' => $storedPath,
                    'file_name' => mb_substr((string) $file->getClientOriginalName(), 0, 150),
                    'mime_type' => $mimeType,
                    'file_size' => $fileSize,
                    'original_file_size' => $fileSize,
                    'compressed_file_size' => $fileSize,
                    'note' => $note,
                    'uploaded_by' => $operator?->id,
                    'uploaded_by_name_snapshot' => $operator?->name,
                ]);
            });
        } catch (\Throwable $exception) {
            if (is_string($storedPath) && $storedPath !== '') {
                $this->cleanupFailedUpload($storedPath, (int) $execution->id);
                // Tandai sudah dibersihkan agar pemanggil tidak menghapus dua kali.
                $storedPath = null;
            }

            throw $exception;
        }
    }

    /**
     * Hapus hanya file yang dibuat oleh operasi upload yang gagal.
     * File yang masih direferensikan baris media tidak boleh dihapus.
     */
    public function cleanupFailedUpload(string $path, int $executionId): void
    {
        try {
            $stillReferenced = PmExecutionMedia::query()
                ->where(function ($query) use ($path): void {
                    $query->where('file_path', $path)->orWhere('original_file_path', $path);
                })
                ->exists();

            if ($stillReferenced) {
                return;
            }

            // File lama berada di disk publik, file baru di disk privat; cleanup
            // wajib menghapus dari disk yang benar-benar menyimpan path tersebut.
            if (Storage::disk(self::diskForPath($path))->delete($path) === false) {
                Log::warning('Media PM upload cleanup failed: Storage::delete() returned false', [
                    'pm_execution_id' => $executionId,
                    'path' => $path,
                ]);
            }
        } catch (\Throwable $exception) {
            Log::warning('Media PM upload cleanup failed: exception during Storage::delete()', [
                'pm_execution_id' => $executionId,
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Membersihkan file media setelah transaksi luar berhasil commit.
     * Dipanggil terpisah agar kegagalan filesystem tidak membatalkan lifecycle database.
     *
     * @param  array<int, string>  $paths
     */
    public function cleanupDeletedMediaFiles(array $paths, int $executionId, int $mediaId): void
    {
        foreach (array_values(array_unique($paths)) as $path) {
            try {
                if (Storage::disk(self::diskForPath($path))->delete($path) === false) {
                    Log::warning('Media PM cleanup failed: Storage::delete() returned false', [
                        'pm_execution_id' => $executionId,
                        'pm_execution_media_id' => $mediaId,
                        'path' => $path,
                        'error' => 'Storage::delete() returned false',
                    ]);
                }
            } catch (\Throwable $exception) {
                Log::warning('Media PM cleanup failed: exception during Storage::delete()', [
                    'pm_execution_id' => $executionId,
                    'pm_execution_media_id' => $mediaId,
                    'path' => $path,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * Hapus media PM dengan proteksi lifecycle.
     * Kunci execution sebelum media agar submit bersamaan tidak dapat
     * meloloskan penghapusan saat status bukan in_progress.
     *
     * @return array<int, string> Path file yang perlu dibersihkan setelah commit.
     *
     * @throws ValidationException
     */
    public function deleteMedia(
        PmExecutionMedia $media,
        ?int $expectedExecutionId = null,
        ?int $machineId = null,
        bool $deferCleanup = false,
    ): array {
        $pathsToClean = [];

        DB::transaction(function () use ($media, $expectedExecutionId, $machineId, &$pathsToClean): void {
            // ADR-003: kunci execution lebih dahulu agar media tidak dihapus setelah menjadi bukti transaksi.
            $execution = PmExecution::query()->lockForUpdate()->findOrFail($media->pm_execution_id);
            $lockedMedia = PmExecutionMedia::query()->lockForUpdate()->findOrFail($media->id);

            if (($expectedExecutionId !== null && (int) $execution->id !== $expectedExecutionId)
                || ($machineId !== null && (int) $execution->machine_id !== $machineId)
                || (int) $lockedMedia->pm_execution_id !== (int) $execution->id
                || ($execution->hasV2Definition() && $expectedExecutionId === null)) {
                throw ValidationException::withMessages([
                    'execution_id' => 'Media bukan milik execution canonical yang sedang dikerjakan.',
                ]);
            }

            // Hanya status in_progress yang diizinkan menghapus media.
            if ($execution->status !== 'in_progress') {
                throw ValidationException::withMessages([
                    'media' => 'Media PM hanya dapat dihapus saat PM sedang dikerjakan.',
                ]);
            }

            // Snapshot path sebelum delete dan deduplikasi agar path yang sama tidak dihapus dua kali.
            $pathsToClean = array_values(array_unique(array_filter([
                $lockedMedia->file_path !== '' ? $lockedMedia->file_path : null,
                $lockedMedia->original_file_path ?: null,
            ])));

            // Hapus baris media dalam database; filesystem cleanup berada di luar transaksi.
            $lockedMedia->delete();
        });

        if (! $deferCleanup) {
            $this->cleanupDeletedMediaFiles($pathsToClean, (int) $media->pm_execution_id, (int) $media->id);
        }

        return $pathsToClean;
    }
}
