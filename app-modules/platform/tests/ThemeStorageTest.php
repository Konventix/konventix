<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Actions\CompileThemeStylesheet;
use Konventix\Platform\Actions\EnsureBrandTheme;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Jobs\PurgeBrandMedia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * Where a theme file lives and how it is named (ADR-0074, D-THM-05): on the
 * media disk, under a name that is its content hash, rewritten only when
 * the content changes.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('writes a brand theme under the brand on the brand media disk, named by its content', function (): void {
    $brand = Brand::factory()->create();
    $theme = Theme::factory()->forBrand($brand)
        ->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 45%)'], [], null, null))
        ->create();

    $compiled = app(CompileThemeStylesheet::class)->handle($theme);

    $css = ThemeStylesheet::compile($compiled->document, []);
    // Derivation: the name is the first 16 hex digits of the SHA-256 of the
    // file's own bytes; a brand without its own bucket writes to `media`.
    $hash = substr(hash('sha256', $css), 0, 16);

    expect($compiled->css_disk)->toBe('media')
        ->and($compiled->css_hash)->toBe($hash)
        ->and($compiled->css_path)->toBe("{$brand->getKey()}/themes/{$theme->getKey()}/{$hash}.css")
        ->and(Storage::disk('media')->get($compiled->css_path))->toBe($css);
});

it('writes a catalogue theme under themes/ on the operator media disk', function (): void {
    $theme = app(CompileThemeStylesheet::class)->handle(Theme::factory()->create());

    expect($theme->css_disk)->toBe('media')
        ->and($theme->css_path)->toBe("themes/{$theme->getKey()}/{$theme->css_hash}.css");

    Storage::disk('media')->assertExists($theme->css_path);
});

it('keeps the name for unchanged content and writes a new file, removing the old one, after a change', function (): void {
    $compile = app(CompileThemeStylesheet::class);
    $theme = $compile->handle(Theme::factory()->create());
    $first = $theme->css_path;

    expect($compile->handle($theme->refresh())->css_path)->toBe($first);

    $theme->document = ThemeDocumentData::ofParts(['accent' => 'hsl(210 90% 40%)'], [], null, null);
    $theme->save();

    $second = $compile->handle($theme)->css_path;

    expect($second)->not->toBe($first);
    Storage::disk('media')->assertExists($second);
    Storage::disk('media')->assertMissing($first);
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
        ->and($brand->default_theme_id)->toBe($theme->getKey());

    Storage::disk('media')->assertExists($theme->css_path);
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

it('hands the theme file disk to the purge when the brand is deleted', function (): void {
    Queue::fake([PurgeBrandMedia::class]);

    $brand = Brand::factory()->create();
    app(EnsureBrandTheme::class)->handle($brand);

    $brand->delete();

    // Derivation: the brand has no media items, so the theme file is the
    // only reason `media` is in the list.
    Queue::assertPushed(PurgeBrandMedia::class, fn (PurgeBrandMedia $job): bool => $job->disks === ['media']);
});

it('reads only non-empty strings from the offered theme list', function (): void {
    $brand = Brand::factory()->create();
    $brand->forceFill(['offered_theme_ids' => ['01A', '', null, 5, ['x'], '01B']])->save();

    // Derivation: of the six raw JSON values only the two non-empty strings
    // are theme ids; a hand-edited row must not break every brand page.
    expect($brand->fresh()->offeredThemeIds())->toBe(['01A', '01B']);
});
