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
