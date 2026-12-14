<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DownloadRelease extends Model
{
    protected $fillable = [
        'name', 'version', 'release_notes', 'apk_path', 'zip_path', 'is_published', 'created_by',
    ];

    private array $obsoleteFilePaths = [];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'apk_size_bytes' => 'integer',
            'zip_size_bytes' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (DownloadRelease $release): void {
            $release->created_by ??= auth()->id();
        });

        static::saving(function (DownloadRelease $release): void {
            if ($release->is_published && ! $release->apk_path) {
                throw ValidationException::withMessages([
                    'apk_path' => 'An Android APK is required before publishing a release.',
                ]);
            }

            foreach (['apk', 'zip'] as $fileType) {
                $pathColumn = "{$fileType}_path";
                if (! $release->isDirty($pathColumn)) {
                    continue;
                }

                $path = $release->{$pathColumn};
                if ($path === null) {
                    $release->forceFill([
                        "{$fileType}_size_bytes" => null,
                        "{$fileType}_sha256" => null,
                    ]);

                    continue;
                }

                $disk = Storage::disk('local');
                if (! $disk->exists($path)) {
                    throw ValidationException::withMessages([
                        $pathColumn => "The uploaded {$fileType} release file is missing from private storage.",
                    ]);
                }

                $sha256 = hash_file('sha256', $disk->path($path));
                if (! is_string($sha256)) {
                    throw ValidationException::withMessages([
                        $pathColumn => "Unable to calculate the {$fileType} release checksum.",
                    ]);
                }

                $release->forceFill([
                    "{$fileType}_size_bytes" => (int) $disk->size($path),
                    "{$fileType}_sha256" => $sha256,
                ]);
            }

            if ($release->is_published) {
                $release->published_at ??= now();
            } else {
                $release->published_at = null;
            }
        });

        static::updating(function (DownloadRelease $release): void {
            if (
                $release->is_published
                && ($release->isDirty('version') || $release->isDirty('apk_path') || $release->isDirty('zip_path'))
            ) {
                throw ValidationException::withMessages([
                    'is_published' => 'Unpublish this release before replacing its version or files.',
                ]);
            }

            foreach (['apk_path', 'zip_path'] as $pathColumn) {
                if ($release->isDirty($pathColumn) && $previousPath = $release->getOriginal($pathColumn)) {
                    $release->obsoleteFilePaths[] = $previousPath;
                }
            }
        });

        static::updated(function (DownloadRelease $release): void {
            $release->deletePrivateFiles($release->obsoleteFilePaths);
            $release->obsoleteFilePaths = [];
        });

        static::deleted(function (DownloadRelease $release): void {
            $release->deletePrivateFiles([$release->apk_path, $release->zip_path]);
        });
    }

    /**
     * @param  array<int, string|null>  $paths
     */
    private function deletePrivateFiles(array $paths): void
    {
        foreach (array_filter(array_unique($paths)) as $path) {
            if (! Storage::disk('local')->delete($path)) {
                Log::warning('Unable to remove an obsolete app release file.', [
                    'download_release_id' => $this->getKey(),
                    'path' => $path,
                ]);
            }
        }
    }
}
