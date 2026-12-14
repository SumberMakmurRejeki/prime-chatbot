<?php

namespace App\Services\Breakdown;

use App\Models\BreakdownMedia;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class BreakdownMediaService
{
    /**
     * Disk privat untuk media breakdown baru. File historis yang sudah berada
     * di disk publik tetap dibaca dan dipindah di dalam disk asalnya; file
     * historis tidak dihapus sebagai efek samping runtime.
     */
    public const PRIVATE_DISK = 'local';

    /**
     * @var array<int, string>
     */
    private const MEDIA_MIME_ALLOWLIST = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'video/mp4',
        'video/quicktime',
        'video/x-msvideo',
        'video/x-matroska',
        'video/webm',
    ];

    /**
     * Disk tempat file path berada; path historis di disk publik tetap
     * diperlakukan sebagai file publik, sisanya dianggap privat.
     */
    public static function diskForPath(string $path): string
    {
        return Storage::disk('public')->exists($path) ? 'public' : self::PRIVATE_DISK;
    }

    /**
     * @return array{id:string,file_type:string,file_path:string,file_name:string,mime_type:string,file_size:int,original_file_path:string,original_file_size:int,compressed_file_size:int}
     */
    public function storeTemporary(UploadedFile $file): array
    {
        $validated = $this->validateAndStoreFile($file, 'breakdown-media-temp');
        $validated['id'] = (string) str()->uuid();

        return $validated;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $temporaryMedia
     */
    public function persistTemporaryToBreakdown(int $breakdownId, Collection $temporaryMedia, ?User $uploader, ?string $note = null): void
    {
        foreach ($temporaryMedia as $media) {
            $sourcePath = (string) $media['file_path'];
            $targetPath = str_replace('breakdown-media-temp/', 'breakdown-media/', $sourcePath);

            // Temp baru berada di disk privat; temp historis yang sudah berada
            // di disk publik tetap dipindahkan di dalam disk asalnya. Sumber
            // historis tidak pernah disalin lalu dihapus sebagai efek samping
            // runtime, dan Flysystem tidak mendukung move lintas disk.
            $sourceDisk = self::diskForPath($sourcePath);
            if (Storage::disk($sourceDisk)->exists($sourcePath)) {
                Storage::disk($sourceDisk)->move($sourcePath, $targetPath);
            }

            BreakdownMedia::query()->create([
                'breakdown_id' => $breakdownId,
                'file_type' => (string) $media['file_type'],
                'file_path' => $targetPath,
                'original_file_path' => $targetPath,
                'file_name' => (string) $media['file_name'],
                'mime_type' => (string) $media['mime_type'],
                'file_size' => (int) $media['file_size'],
                'original_file_size' => (int) $media['original_file_size'],
                'compressed_file_size' => (int) $media['compressed_file_size'],
                'note' => $note,
                'uploaded_by' => $uploader?->id,
                'uploaded_by_name_snapshot' => $uploader?->name,
            ]);
        }
    }

    public function persistUploadedFileToBreakdown(int $breakdownId, UploadedFile $file, ?User $uploader, ?string $note = null): void
    {
        $stored = $this->validateAndStoreFile($file, 'breakdown-media');

        BreakdownMedia::query()->create([
            'breakdown_id' => $breakdownId,
            'file_type' => $stored['file_type'],
            'file_path' => $stored['file_path'],
            'original_file_path' => $stored['original_file_path'],
            'file_name' => $stored['file_name'],
            'mime_type' => $stored['mime_type'],
            'file_size' => $stored['file_size'],
            'original_file_size' => $stored['original_file_size'],
            'compressed_file_size' => $stored['compressed_file_size'],
            'note' => $note,
            'uploaded_by' => $uploader?->id,
            'uploaded_by_name_snapshot' => $uploader?->name,
        ]);
    }

    public function deleteTemporaryById(array &$sessionMedia, string $tempId): void
    {
        foreach ($sessionMedia as $index => $media) {
            if (($media['id'] ?? null) !== $tempId) {
                continue;
            }

            $path = (string) ($media['file_path'] ?? '');
            if ($path !== '') {
                Storage::disk(self::diskForPath($path))->delete($path);
            }

            unset($sessionMedia[$index]);
        }

        $sessionMedia = array_values($sessionMedia);
    }

    /**
     * @return array{file_type:string,file_path:string,file_name:string,mime_type:string,file_size:int,original_file_path:string,original_file_size:int,compressed_file_size:int}
     */
    protected function validateAndStoreFile(UploadedFile $file, string $directory): array
    {
        $mimeType = (string) $file->getMimeType();
        $fileSize = (int) $file->getSize();

        // Allowlist MIME konten aktual; prefix image/video saja tidak cukup
        // karena format berbahaya seperti SVG dapat menyamar sebagai gambar.
        if (! in_array($mimeType, self::MEDIA_MIME_ALLOWLIST, true)) {
            throw ValidationException::withMessages([
                'media_file' => 'File harus berupa foto atau video.',
            ]);
        }

        if (str_starts_with($mimeType, 'image/')) {
            $fileType = 'photo';
            $maxSize = 5 * 1024 * 1024;
        } else {
            $fileType = 'video';
            $maxSize = 50 * 1024 * 1024;
        }

        if ($fileSize > $maxSize) {
            throw ValidationException::withMessages([
                'media_file' => $fileType === 'photo' ? 'Ukuran foto maksimal 5 MB.' : 'Ukuran video maksimal 50 MB.',
            ]);
        }

        // Media baru disimpan di disk privat agar tidak dapat diakses langsung
        // melalui URL publik; preview persisten memakai endpoint terautentikasi.
        $storedPath = $file->store($directory, self::PRIVATE_DISK);

        return [
            'file_type' => $fileType,
            'file_path' => $storedPath,
            'file_name' => $file->getClientOriginalName(),
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'original_file_path' => $storedPath,
            'original_file_size' => $fileSize,
            'compressed_file_size' => $fileSize,
        ];
    }
}
