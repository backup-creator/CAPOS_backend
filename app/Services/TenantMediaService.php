<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantMediaService
{
    public function store(UploadedFile $upload, string $directory, ?string $previousPath = null): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages([
                'image' => ['Image optimization is unavailable on this server. Install the PHP GD extension and retry.'],
            ]);
        }

        $imageInfo = getimagesize($upload->getRealPath());
        if ($imageInfo === false || $imageInfo[0] * $imageInfo[1] > 12000000) {
            throw ValidationException::withMessages([
                'image' => ['The uploaded image is invalid or exceeds the 12-megapixel limit.'],
            ]);
        }

        $image = imagecreatefromstring(file_get_contents($upload->getRealPath()));
        if ($image === false) {
            throw ValidationException::withMessages(['image' => ['The uploaded image could not be decoded.']]);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, 1200 / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $optimized = imagecreatetruecolor($targetWidth, $targetHeight);
        $white = imagecolorallocate($optimized, 255, 255, 255);
        imagefill($optimized, 0, 0, $white);
        imagecopyresampled($optimized, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        ob_start();
        imagejpeg($optimized, null, 80);
        $contents = ob_get_clean();
        imagedestroy($image);
        imagedestroy($optimized);

        if (! is_string($contents) || $contents === '') {
            throw ValidationException::withMessages(['image' => ['The uploaded image could not be optimized.']]);
        }

        $tenant = Tenant::query()->findOrFail(request()->user()->tenant_id);
        app(EntitlementService::class)->assertStorageCapacity($tenant, strlen($contents));

        $path = trim($directory, '/').'/'.Str::uuid().'.jpg';
        if (! Storage::disk('public')->put($path, $contents)) {
            throw new \RuntimeException('The optimized image could not be saved to public storage.');
        }

        $tenant->increment('storage_used_bytes', strlen($contents));
        if ($previousPath) {
            $this->delete($previousPath);
        }

        return $path;
    }

    public function delete(string $path): void
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            return;
        }

        $size = $disk->size($path);
        $disk->delete($path);

        $tenantId = request()->user()?->tenant_id;
        if ($tenantId) {
            Tenant::query()->whereKey($tenantId)->decrement('storage_used_bytes', min($size, (int) Tenant::query()->findOrFail($tenantId)->storage_used_bytes));
        }
    }
}
