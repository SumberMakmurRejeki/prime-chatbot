<?php

namespace App\Services\Master;

use App\Models\Machine;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Menghasilkan QR mesin langsung dengan bacon-qr-code 3.x.
 */
class QrCodeService
{
    public function createUniqueToken(): string
    {
        do {
            $token = 'qr-'.Str::lower((string) Str::ulid());
        } while (Machine::query()->where('qr_token', $token)->exists());

        return $token;
    }

    public function buildTargetUrl(Machine $machine): string
    {
        return url("/qr/{$machine->qr_token}");
    }

    public function buildStoragePath(Machine $machine): string
    {
        return sprintf('qr-codes/%s.svg', Str::lower($machine->machine_code));
    }

    public function generateForMachine(Machine $machine): string
    {
        $path = $this->buildStoragePath($machine);

        // Render langsung dengan bacon-qr-code 3.x karena simple-qrcode 4.2
        // mengunci bacon 2.x yang tidak kompatibel dengan Laravel 13/Fortify.
        // Kontrak output dipertahankan: SVG ukuran 320 dengan margin 1 modul.
        $renderer = new ImageRenderer(
            new RendererStyle(320, 1),
            new SvgImageBackEnd,
        );
        $qrMarkup = (new Writer($renderer))->writeString($this->buildTargetUrl($machine));

        Storage::disk('public')->put($path, $qrMarkup);

        return $path;
    }

    public function deleteForMachine(Machine $machine): void
    {
        if ($machine->qr_code_path) {
            Storage::disk('public')->delete($machine->qr_code_path);
        }
    }

    public function deletePath(?string $path): void
    {
        // Path kosong aman diabaikan; false dari storage harus terlihat oleh caller.
        if ($path === null || $path === '') {
            return;
        }

        $deleted = Storage::disk('public')->delete($path);

        if ($deleted === false) {
            throw new \RuntimeException("Failed to delete QR code asset [{$path}].");
        }
    }
}
