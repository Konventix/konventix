<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Jobs\PurgeBrandMedia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\EnsureBrandTheme;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * Where a theme's stylesheet lives and how it is named (ADR-0074, D-THM-05):
 * on the theme's own row, under a hash of its content, rewritten only when
 * the content changes — never as a file on a media disk. The fake media
 * disk is here only to prove that nothing is written to it.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('stores a brand theme\'s stylesheet on its row, named by its content, and writes no file', function (): void {
    $brand = Brand::factory()->create();
    $theme = Theme::factory()->forBrand($brand)
        ->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null))
        ->create();

    $compiled = app(CompileThemeStylesheet::class)->handle($theme);

    $css = ThemeStylesheet::compile($compiled->document, []);
    // Derivation: the name is the first 16 hex digits of the SHA-256 of the
    // stylesheet's own bytes.
    $hash = substr(hash('sha256', $css), 0, 16);

    expect($compiled->css)->toBe($css)
        ->and($compiled->css_hash)->toBe($hash)
        ->and($compiled->refresh()->css)->toBe($css)
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('stores a catalogue theme\'s stylesheet on its row as well', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(Theme::factory()->create());

    expect($theme->refresh()->css)->toBe(ThemeStylesheet::compile($theme->document, []))
        ->and($theme->css_hash)->toBe(substr(hash('sha256', (string) $theme->css), 0, 16))
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('keeps the hash for unchanged content and stores new bytes under a new hash after a change', function (): void {
    $compile = app(CompileThemeStylesheet::class);
    $theme = $compile->handle(Theme::factory()->create());
    $first = $theme->css_hash;

    expect($compile->handle($theme->refresh())->css_hash)->toBe($first);

    $theme->document = ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 40%)'], [], null, null);
    $theme->save();

    $second = $compile->handle($theme)->refresh();

    expect($second->css_hash)->not->toBe($first)
        ->and($second->css)->toContain('--accent:hsl(210 90% 40%)');
});

it('gives a brand its brand theme once, from its pre-v3 columns, and makes it the default', function (): void {
    $brand = Brand::factory()->create([
        'theme_tokens' => ['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff'],
        'theme_tokens_dark' => ['accent' => 'hsl(210 90% 70%)'],
    ]);

    $theme = app(EnsureBrandTheme::class)->handle($brand);
    $again = app(EnsureBrandTheme::class)->handle($brand);

    expect($again->getKey())->toBe($theme->getKey())
        ->and(Theme::query()->brandThemeOf((string) $brand->getKey())->count())->toBe(1)
        ->and($theme->scope)->toBe(Theme::SCOPE_BRAND)
        ->and($theme->name)->toBe($brand->name)
        ->and($theme->document->tokens)->toBe(['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff'])
        ->and($theme->document->darkTokens)->toBe(['accent' => 'hsl(210 90% 70%)'])
        ->and($brand->default_theme_id)->toBe($theme->getKey())
        ->and($theme->css)->not->toBeNull();
});

it('truncates a long brand name to the 80 characters a theme name holds', function (): void {
    $brand = Brand::factory()->create(['name' => str_repeat('a', 100)]);

    $theme = app(EnsureBrandTheme::class)->handle($brand);

    // Derivation: themes.name is string(80); the first 80 of 100 'a's.
    expect($theme->name)->toBe(str_repeat('a', 80));
});

it('leaves a default the brand already chose', function (): void {
    $catalogue = Theme::factory()->create();
    $brand = Brand::factory()->create();
    $brand->forceFill(['default_theme_id' => $catalogue->getKey()])->save();

    app(EnsureBrandTheme::class)->handle($brand);

    expect($brand->default_theme_id)->toBe($catalogue->getKey());
});

it('holds a brand to at most one brand theme', function (): void {
    $brand = Brand::factory()->create();
    Theme::factory()->forBrand($brand)->create();

    expect(fn () => Theme::factory()->forBrand($brand)->create())->toThrow(QueryException::class);
});

it('refuses a catalogue theme that names a brand', function (): void {
    $brand = Brand::factory()->create();

    expect(fn () => Theme::factory()->create(['brand_id' => $brand->getKey()]))->toThrow(QueryException::class);
});

it('queues no media purge for a brand whose only stored thing is its theme', function (): void {
    Queue::fake([PurgeBrandMedia::class]);

    $brand = Brand::factory()->create();
    app(EnsureBrandTheme::class)->handle($brand);

    $brand->delete();

    // The stylesheet went with the row (the foreign key cascades): there is
    // no file on any disk left to purge.
    Queue::assertNotPushed(PurgeBrandMedia::class);
});

it('reads only non-empty strings from the offered theme list', function (): void {
    $brand = Brand::factory()->create();
    $brand->forceFill(['offered_theme_ids' => ['01A', '', null, 5, ['x'], '01B']])->save();

    // Derivation: of the six raw JSON values only the two non-empty strings
    // are theme ids; a hand-edited row must not break every brand page.
    expect($brand->fresh()->offeredThemeIds())->toBe(['01A', '01B']);
});
