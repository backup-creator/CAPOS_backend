<?php

namespace App\Http\Controllers;

use App\Models\DownloadRelease;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadReleaseController extends Controller
{
    public function index(): Response
    {
        $releases = DownloadRelease::query()
            ->where('is_published', true)
            ->orderByDesc('published_at')
            ->get()
            ->map(fn (DownloadRelease $release): array => [
                'id' => $release->id,
                'name' => $release->name,
                'version' => $release->version,
                'release_notes' => $release->release_notes,
                'published_at' => $release->published_at?->toIso8601String(),
                'files' => collect([
                    'apk' => [
                        'label' => 'Android APK',
                        'path' => $release->apk_path,
                        'size_bytes' => $release->apk_size_bytes,
                        'sha256' => $release->apk_sha256,
                    ],
                    'zip' => [
                        'label' => 'ZIP package',
                        'path' => $release->zip_path,
                        'size_bytes' => $release->zip_size_bytes,
                        'sha256' => $release->zip_sha256,
                    ],
                ])->filter(fn (array $file): bool => $file['path'] !== null)
                    ->map(fn (array $file, string $format): array => [
                        'label' => $file['label'],
                        'url' => route('downloads.file', [$release, $format]),
                        'size_bytes' => $file['size_bytes'],
                        'sha256' => $file['sha256'],
                    ])->values(),
            ]);

        return Inertia::render('Downloads', ['releases' => $releases]);
    }

    public function download(DownloadRelease $downloadRelease, string $format): StreamedResponse
    {
        abort_unless($downloadRelease->is_published, 404);
        abort_unless(in_array($format, ['apk', 'zip'], true), 404);

        $path = $downloadRelease->{"{$format}_path"};
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        $version = preg_replace('/[^A-Za-z0-9._+-]/', '-', $downloadRelease->version);
        $filename = $format === 'apk'
            ? "capos-android-v{$version}.apk"
            : "capos-package-v{$version}.zip";
        $contentType = $format === 'apk'
            ? 'application/vnd.android.package-archive'
            : 'application/zip';

        return Storage::disk('local')->download($path, $filename, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
