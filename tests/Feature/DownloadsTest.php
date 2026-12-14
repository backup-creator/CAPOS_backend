<?php

namespace Tests\Feature;

use App\Models\DownloadRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DownloadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_download_page_renders_the_empty_state_without_published_releases(): void
    {
        $this->get('/downloads')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Downloads')
                ->has('releases', 0));
    }

    public function test_only_published_releases_are_listed_and_files_are_served_from_private_storage(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('release-downloads/capos.apk', 'apk-binary-content');
        Storage::disk('local')->put('release-downloads/capos.zip', 'zip-binary-content');

        $published = DownloadRelease::query()->create([
            'name' => 'CA-POS Android App',
            'version' => '1.2.0',
            'release_notes' => 'First published release.',
            'apk_path' => 'release-downloads/capos.apk',
            'zip_path' => 'release-downloads/capos.zip',
            'is_published' => true,
        ]);
        DownloadRelease::query()->create([
            'name' => 'Draft App',
            'version' => '1.3.0',
            'apk_path' => 'release-downloads/capos.apk',
            'is_published' => false,
        ]);

        $this->get('/downloads')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Downloads')
                ->has('releases', 1)
                ->where('releases.0.version', '1.2.0')
                ->where('releases.0.files.0.sha256', hash('sha256', 'apk-binary-content'))
                ->where('releases.0.files.1.sha256', hash('sha256', 'zip-binary-content')))
            ->assertDontSee('release-downloads/capos.apk')
            ->assertDontSee('1.3.0');

        $this->get(route('downloads.file', [$published, 'apk']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.android.package-archive')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertStreamedContent('apk-binary-content');

        $this->get(route('downloads.file', [$published, 'zip']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/zip')
            ->assertStreamedContent('zip-binary-content');
    }

    public function test_drafts_and_missing_files_cannot_be_downloaded(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('release-downloads/draft.apk', 'draft-content');

        $draft = DownloadRelease::query()->create([
            'name' => 'Draft App',
            'version' => '2.0.0',
            'apk_path' => 'release-downloads/draft.apk',
            'is_published' => false,
        ]);

        $this->get(route('downloads.file', [$draft, 'apk']))->assertNotFound();
        $this->get(route('downloads.file', [$draft, 'zip']))->assertNotFound();
        $this->get('/sitemap.xml')->assertOk()->assertSee('/downloads', false);
        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee('Sitemap: '.rtrim(config('app.url'), '/').'/sitemap.xml', false);
    }

    public function test_a_release_cannot_be_published_without_an_apk(): void
    {
        $this->expectException(ValidationException::class);

        DownloadRelease::query()->create([
            'name' => 'Incomplete App',
            'version' => '3.0.0',
            'is_published' => true,
        ]);
    }

    public function test_published_release_files_must_be_unpublished_before_replacement(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('release-downloads/old.apk', 'old-content');
        Storage::disk('local')->put('release-downloads/new.apk', 'new-content');

        $release = DownloadRelease::query()->create([
            'name' => 'CA-POS Android App',
            'version' => '4.0.0',
            'apk_path' => 'release-downloads/old.apk',
            'is_published' => true,
        ]);
        $release->apk_path = 'release-downloads/new.apk';

        try {
            $release->save();
            $this->fail('Published release files should not be replaced.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('is_published', $exception->errors());
        }

        Storage::assertExists('release-downloads/old.apk');
        $this->assertDatabaseHas('download_releases', [
            'id' => $release->id,
            'apk_path' => 'release-downloads/old.apk',
        ]);

        $release->refresh();
        $release->is_published = false;
        $release->save();
        $release->apk_path = 'release-downloads/new.apk';
        $release->save();

        Storage::assertMissing('release-downloads/old.apk');
        $this->assertDatabaseHas('download_releases', [
            'id' => $release->id,
            'apk_path' => 'release-downloads/new.apk',
        ]);
    }
}
