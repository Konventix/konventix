<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Actions\CompileThemeStylesheet;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;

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

it('answers 404 for a stale hash, an unknown theme, a theme without a file and a file gone from the disk', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(Theme::factory()->create());
    $uncompiled = Theme::factory()->create();

    $this->get("/theme-assets/css/{$theme->getKey()}/0000000000000000.css")->assertNotFound();
    $this->get('/theme-assets/css/'.Str::ulid().'/'.$theme->css_hash.'.css')->assertNotFound();
    $this->get("/theme-assets/css/{$uncompiled->getKey()}/{$theme->css_hash}.css")->assertNotFound();

    Storage::disk('media')->delete((string) $theme->css_path);

    $this->get((string) $theme->stylesheetUrl())->assertNotFound();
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
