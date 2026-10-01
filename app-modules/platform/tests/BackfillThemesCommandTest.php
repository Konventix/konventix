<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * The deploy step of the theme catalogue (spec §3 "Migration", plan
 * "Resolved" 7): a brand themed before v3 keeps exactly its look, because
 * its file declares exactly what the old inline block declared.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('gives every brand its brand theme, compiled to exactly the declarations the old block injected', function (): void {
    $themed = Brand::factory()->create([
        'slug' => 'backfill-themed',
        'theme_tokens' => ['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff'],
        'theme_tokens_dark' => ['accent' => 'hsl(210 90% 70%)'],
    ]);
    $plain = Brand::factory()->create(['slug' => 'backfill-plain']);

    $this->artisan('themes:backfill')
        ->expectsOutputToContain('brand theme(s) created')
        ->assertSuccessful();

    $theme = Theme::query()->brandThemeOf((string) $themed->getKey())->firstOrFail();
    $css = (string) Storage::disk('media')->get((string) $theme->css_path);

    // Derivation: the old `<style id="konventix-brand-tokens">` declared
    // `--accent: hsl(210 90% 45%)` and `--on-accent: #ffffff` on `:root` and
    // `--accent: hsl(210 90% 70%)` on `.dark`, and nothing else.
    expect(ThemeStylesheet::declarationsIn($css, ThemeStylesheet::LIGHT_SELECTOR))->toBe(['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff'])
        ->and(ThemeStylesheet::declarationsIn($css, ThemeStylesheet::DARK_SELECTOR))->toBe(['accent' => 'hsl(210 90% 70%)'])
        ->and($themed->refresh()->default_theme_id)->toBe($theme->getKey());

    $plainTheme = Theme::query()->brandThemeOf((string) $plain->getKey())->firstOrFail();

    // An untouched brand declares nothing: the platform look, as before.
    expect(Storage::disk('media')->get((string) $plainTheme->css_path))->toBe("/* konventix.brand-theme/v3 */\n");
});

it('changes nothing on a second run', function (): void {
    $brand = Brand::factory()->create(['theme_tokens' => ['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff']]);

    $this->artisan('themes:backfill')->assertSuccessful();
    $path = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail()->css_path;

    $this->artisan('themes:backfill')
        ->expectsOutputToContain('Themes: 0 brand theme(s) created')
        ->assertSuccessful();

    expect(Theme::query()->brandThemeOf((string) $brand->getKey())->count())->toBe(1)
        ->and(Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail()->css_path)->toBe($path);
});

it('writes a stylesheet again that went missing from the disk', function (): void {
    $brand = Brand::factory()->create();

    $this->artisan('themes:backfill')->assertSuccessful();
    $theme = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail();
    Storage::disk('media')->delete((string) $theme->css_path);

    $this->artisan('themes:backfill')->assertSuccessful();

    Storage::disk('media')->assertExists((string) $theme->refresh()->css_path);
});

// Ruling C10: the backfill runs inside konventix:migrate, which gates every
// role, so one broken brand disk must not abort the deploy.
it('reports a brand whose disk fails, exits 0 and still gives the others their theme', function (): void {
    $broken = Brand::factory()->create(['slug' => 'backfill-broken']);
    $fine = Brand::factory()->create(['slug' => 'backfill-fine']);
    BrandStorageSetting::factory()->create(['brand_id' => $broken->getKey()]);

    $failing = Mockery::mock(Filesystem::class);
    $failing->shouldReceive('exists', 'put')->andThrow(new RuntimeException('disk does not resolve'));
    app(DiskResolver::class)->use('media:'.$broken->getKey(), $failing);

    $this->artisan('themes:backfill')
        ->expectsOutputToContain('disk does not resolve')
        ->expectsOutputToContain('failed')
        ->assertSuccessful();

    $fineTheme = Theme::query()->brandThemeOf((string) $fine->getKey())->firstOrFail();
    Storage::disk('media')->assertExists((string) $fineTheme->css_path);
});

it('reports a theme whose stylesheet cannot be rewritten, exits 0 and still compiles the others', function (): void {
    $broken = Brand::factory()->create(['slug' => 'backfill-broken-theme']);
    $fine = Brand::factory()->create(['slug' => 'backfill-fine-theme']);
    BrandStorageSetting::factory()->create(['brand_id' => $broken->getKey()]);
    $diskName = 'media:'.$broken->getKey();

    // First run: the brand's disk works, so its theme row and file exist.
    app(DiskResolver::class)->use($diskName, Storage::fake('backfill-broken-disk'));
    $this->artisan('themes:backfill')->assertSuccessful();

    $brokenTheme = Theme::query()->brandThemeOf((string) $broken->getKey())->firstOrFail();
    $fineTheme = Theme::query()->brandThemeOf((string) $fine->getKey())->firstOrFail();
    Storage::disk('media')->delete((string) $fineTheme->css_path);

    // Then the bucket breaks: the row exists, so the Theme pass must fail.
    $failing = Mockery::mock(Filesystem::class);
    $failing->shouldReceive('exists', 'put')->andThrow(new RuntimeException('bucket unreachable'));
    app(DiskResolver::class)->use($diskName, $failing);

    // Derivation: the broken brand fails once in the Brand pass (EnsureBrandTheme
    // re-checks its file) and once in the Theme pass, so `failed` is 2; the
    // fine brand's theme is checked, plus one more compiled theme that is not
    // the broken one (checked = 2; the exact second theme is not asserted).
    $this->artisan('themes:backfill')
        ->expectsOutputToContain("Theme {$brokenTheme->getKey()}: bucket unreachable")
        ->expectsOutputToContain('0 brand theme(s) created, 2 stylesheet(s) checked, 2 failed')
        ->assertSuccessful();

    Storage::disk('media')->assertExists((string) $fineTheme->refresh()->css_path);
});
