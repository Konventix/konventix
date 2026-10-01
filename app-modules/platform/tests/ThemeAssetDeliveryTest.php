<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Actions\CompileThemeStylesheet;
use Konventix\Platform\Actions\UpdateBrandStorageSettings;
use Konventix\Platform\Data\BrandStorageSettingsData;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Storage\DiskResolver;

/**
 * Theme files are served by the application, on every host, under URLs a
 * browser may cache for a year (ADR-0074, D-THM-05). Anything that is not
 * the row's current file is a 404 — the client then falls back to the
 * brand default (Review Focus 1).
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('serves a theme stylesheet as immutable CSS', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(
        Theme::factory()->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null))->create(),
    );

    expect($theme->stylesheetUrl())->toBe("/theme-assets/css/{$theme->getKey()}/{$theme->css_hash}.css");

    $response = $this->get((string) $theme->stylesheetUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8')
        // Symfony normalises the directive order, hence the alphabetical
        // spelling (MediaDeliveryTest).
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    expect($response->getContent())->toBe(Storage::disk('media')->get((string) $theme->css_path));
});

it('answers 404 for a stale hash, an unknown theme and a theme without a file', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(Theme::factory()->create());
    $uncompiled = Theme::factory()->create();

    $this->get("/theme-assets/css/{$theme->getKey()}/0000000000000000.css")->assertNotFound();
    $this->get('/theme-assets/css/'.Str::ulid().'/'.$theme->css_hash.'.css')->assertNotFound();
    $this->get("/theme-assets/css/{$uncompiled->getKey()}/{$theme->css_hash}.css")->assertNotFound();

});

it('recompiles a file gone from its disk and serves the same bytes', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(
        Theme::factory()->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null))->create(),
    );
    $path = (string) $theme->css_path;
    $before = (string) Storage::disk('media')->get($path);
    Storage::disk('media')->delete($path);

    $response = $this->get((string) $theme->stylesheetUrl())
        ->assertOk()
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    expect($response->getContent())->toBe($before);
    Storage::disk('media')->assertExists($path);
});

it('serves a brand theme again after the brand\'s own storage was cleared', function (): void {
    $brand = Brand::factory()->create(['slug' => 'heal-brand']);
    BrandStorageSetting::factory()->create(['brand_id' => $brand->getKey()]);
    $diskName = 'media:'.$brand->getKey();
    app(DiskResolver::class)->use($diskName, Storage::fake('heal-brand-bucket'));

    $theme = app(CompileThemeStylesheet::class)->handle(
        Theme::factory()->forBrand($brand)->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null))->create(),
    );
    $url = (string) $theme->stylesheetUrl();

    expect($theme->css_disk)->toBe($diskName);

    app(UpdateBrandStorageSettings::class)->handle((string) $brand->getKey(), new BrandStorageSettingsData(useOwnStorage: false));

    // A new request: the resolver's per-request memo is gone with it.
    app()->forgetInstance(DiskResolver::class);
    Storage::fake('media');

    $this->get($url)->assertOk();

    expect($theme->refresh()->css_disk)->toBe('media')
        ->and(Storage::disk('media')->exists((string) $theme->css_path))->toBeTrue();
});

it('writes nothing when the hash is stale', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(Theme::factory()->create());
    Storage::disk('media')->delete((string) $theme->css_path);

    $this->get("/theme-assets/css/{$theme->getKey()}/0000000000000000.css")->assertNotFound();

    Storage::disk('media')->assertMissing((string) $theme->css_path);
});

it('serves a stylesheet it served once from the cache, without touching the disk again', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(
        Theme::factory()->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null))->create(),
    );
    $before = (string) Storage::disk('media')->get((string) $theme->css_path);

    $this->get((string) $theme->stylesheetUrl())->assertOk();

    // A disk that throws on every call: a read would make the controller
    // 404 (read() swallows the error, the heal's exists() throws too), so
    // a 200 with the same bytes can only come from the cache.
    app(DiskResolver::class)->use('media', Mockery::mock(Filesystem::class));

    $response = $this->get((string) $theme->stylesheetUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    expect($response->getContent())->toBe($before);
});

it('remembers a failed heal for a minute instead of retrying it on every request', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(Theme::factory()->create());
    $url = (string) $theme->stylesheetUrl();

    // A bucket that has lost the file and refuses writes: every heal fails.
    $broken = Mockery::mock(Filesystem::class);
    $broken->shouldReceive('exists')->andReturnFalse();
    $broken->shouldReceive('put')->twice()->andReturnFalse();
    app(DiskResolver::class)->use('media', $broken);

    $this->get($url)->assertNotFound();
    // Within the window: no second compile, no second write (put stays at one).
    $this->get($url)->assertNotFound();

    // Derivation: the failure is remembered for 60 s, so 61 s later the
    // heal runs again — the second and last expected put().
    $this->travel(61)->seconds();

    $this->get($url)->assertNotFound();
});

it('serves a font file as immutable WOFF2 and 404s a stale hash', function (): void {
    $font = ThemeFont::factory()->create();
    Storage::disk('media')->put($font->path, 'wOF2-font-bytes');

    expect($font->fileUrl())->toBe("/theme-assets/fonts/{$font->getKey()}/{$font->file_hash}.woff2");

    $response = $this->get($font->fileUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'font/woff2')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    expect($response->getContent())->toBe('wOF2-font-bytes');

    $this->get("/theme-assets/fonts/{$font->getKey()}/0000000000000000.woff2")->assertNotFound();
});
