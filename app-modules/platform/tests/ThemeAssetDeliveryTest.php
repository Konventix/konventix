<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Actions\CompileThemeStylesheet;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * Theme stylesheets and fonts are served by the application, on every host,
 * under URLs a browser may cache for a year (ADR-0074, D-THM-05). A
 * stylesheet comes from its row (`themes.css`) through the application
 * cache; a font from the media disk. Anything that is not the row's current
 * hash is a 404 — the client then falls back to the brand default (Review
 * Focus 1).
 */
beforeEach(function (): void {
    // Fonts only: theme stylesheets never touch a disk.
    Storage::fake('media');
});

function compiledDeliveryTheme(): Theme
{
    return app(CompileThemeStylesheet::class)->handle(
        Theme::factory()->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null))->create(),
    );
}

it('serves a theme stylesheet as immutable CSS, the bytes of its row', function (): void {
    $theme = compiledDeliveryTheme();

    expect($theme->stylesheetUrl())->toBe("/theme-assets/css/{$theme->getKey()}/{$theme->css_hash}.css");

    $response = $this->get((string) $theme->stylesheetUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8')
        // Symfony normalises the directive order, hence the alphabetical
        // spelling (MediaDeliveryTest).
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    expect($response->getContent())->toBe($theme->refresh()->css)
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('answers 404 for a stale hash, an unknown theme and a theme never compiled', function (): void {
    $theme = compiledDeliveryTheme();
    $uncompiled = Theme::factory()->create();

    $this->get("/theme-assets/css/{$theme->getKey()}/0000000000000000.css")->assertNotFound();
    $this->get('/theme-assets/css/'.Str::ulid().'/'.$theme->css_hash.'.css')->assertNotFound();
    $this->get("/theme-assets/css/{$uncompiled->getKey()}/{$theme->css_hash}.css")->assertNotFound();
});

it('serves a stylesheet it served once from the cache, not from the row again', function (): void {
    $theme = compiledDeliveryTheme();
    $before = (string) $theme->css;

    $this->get((string) $theme->stylesheetUrl())->assertOk();

    // The row's bytes change behind the cache under the same hash (no
    // Action ever does this — the bytes are a function of the hash): a
    // second answer with the old bytes can only come from the cache.
    DB::table('themes')->where('id', $theme->getKey())->update(['css' => '/* changed behind the cache */']);

    $response = $this->get((string) $theme->stylesheetUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    expect($response->getContent())->toBe($before);
});

it('compiles a stylesheet whose row has none yet on its first request and stores it', function (): void {
    $theme = compiledDeliveryTheme();
    $hash = (string) $theme->css_hash;
    // A row from before the stylesheet moved into the database: hash known,
    // bytes not yet stored.
    DB::table('themes')->where('id', $theme->getKey())->update(['css' => null]);

    $response = $this->get("/theme-assets/css/{$theme->getKey()}/{$hash}.css")
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8');

    $expected = ThemeStylesheet::compile($theme->document, []);

    expect($response->getContent())->toBe($expected)
        ->and($theme->refresh()->css)->toBe($expected)
        ->and($theme->css_hash)->toBe($hash);
});

it('compiles nothing for a stale hash', function (): void {
    $theme = compiledDeliveryTheme();
    DB::table('themes')->where('id', $theme->getKey())->update(['css' => null]);

    $this->get("/theme-assets/css/{$theme->getKey()}/0000000000000000.css")->assertNotFound();

    expect($theme->refresh()->css)->toBeNull();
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
