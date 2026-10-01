<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * The deploy step of the theme catalogue (spec §3 "Migration", plan
 * "Resolved" 7): a brand themed before v3 keeps exactly its look, because
 * its stylesheet declares exactly what the old inline block declared.
 */

/**
 * A theme row whose document no longer reads as a v3 document: every
 * compile of it throws, whatever stores the result.
 */
function corruptThemeDocument(Theme $theme): void
{
    DB::table('themes')->where('id', $theme->getKey())->update(['document' => json_encode(['format' => 'broken'])]);
}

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
    $css = (string) $theme->css;

    // Derivation: the old `<style id="konventix-brand-tokens">` declared
    // `--accent: hsl(210 90% 45%)` and `--on-accent: #ffffff` on `:root` and
    // `--accent: hsl(210 90% 70%)` on `.dark`, and nothing else.
    expect(ThemeStylesheet::declarationsIn($css, ThemeStylesheet::LIGHT_SELECTOR))->toBe(['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff'])
        ->and(ThemeStylesheet::declarationsIn($css, ThemeStylesheet::DARK_SELECTOR))->toBe(['accent' => 'hsl(210 90% 70%)'])
        ->and($themed->refresh()->default_theme_id)->toBe($theme->getKey());

    $plainTheme = Theme::query()->brandThemeOf((string) $plain->getKey())->firstOrFail();

    // An untouched brand declares nothing: the platform look, as before.
    expect($plainTheme->css)->toBe("/* konventix.brand-theme/v3 */\n");
});

it('changes nothing on a second run', function (): void {
    $brand = Brand::factory()->create(['theme_tokens' => ['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff']]);

    $this->artisan('themes:backfill')->assertSuccessful();
    $before = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail();

    $this->artisan('themes:backfill')
        ->expectsOutputToContain('Themes: 0 brand theme(s) created')
        ->assertSuccessful();

    expect(Theme::query()->brandThemeOf((string) $brand->getKey())->count())->toBe(1)
        ->and(Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail()->only(['css', 'css_hash', 'updated_at']))
        ->toEqual($before->only(['css', 'css_hash', 'updated_at']));
});

it('compiles every theme whose stylesheet is not stored yet or whose hash is stale', function (): void {
    $brand = Brand::factory()->create();
    $this->artisan('themes:backfill')->assertSuccessful();
    $missing = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail();
    $hash = (string) $missing->css_hash;
    $stale = Theme::factory()->create();

    // A row from before the stylesheet moved into the database, and a row
    // whose hash an older compiler wrote (e.g. before a new declaration).
    DB::table('themes')->where('id', $missing->getKey())->update(['css' => null]);
    DB::table('themes')->where('id', $stale->getKey())->update(['css' => '/* old */', 'css_hash' => '0000000000000000']);

    $this->artisan('themes:backfill')->assertSuccessful();

    $stale->refresh();

    expect($missing->refresh()->css)->toBe(ThemeStylesheet::compile($missing->document, []))
        ->and($missing->css_hash)->toBe($hash)
        ->and($stale->css)->toBe(ThemeStylesheet::compile($stale->document, []))
        ->and($stale->css_hash)->toBe(substr(hash('sha256', (string) $stale->css), 0, 16));
});

// Ruling C10: the backfill runs inside konventix:migrate, which gates every
// role, so one broken theme must not abort the deploy.
it('reports a theme that cannot be compiled, exits 0 and still compiles the others', function (): void {
    $broken = Brand::factory()->create(['slug' => 'backfill-broken-theme']);
    $fine = Brand::factory()->create(['slug' => 'backfill-fine-theme']);

    $this->artisan('themes:backfill')->assertSuccessful();

    $brokenTheme = Theme::query()->brandThemeOf((string) $broken->getKey())->firstOrFail();
    $fineTheme = Theme::query()->brandThemeOf((string) $fine->getKey())->firstOrFail();
    corruptThemeDocument($brokenTheme);
    DB::table('themes')->where('id', $fineTheme->getKey())->update(['css' => null]);

    // Derivation: the broken brand fails once in the Brand pass
    // (EnsureBrandTheme compiles its theme) and once in the Theme pass, so
    // `failed` is 2; the fine brand's theme and the TestCase's own brand
    // theme (`testBrand`, created by the first run) are checked, so
    // `checked` is 2.
    $this->artisan('themes:backfill')
        ->expectsOutputToContain("Brand {$broken->getKey()}:")
        ->expectsOutputToContain("Theme {$brokenTheme->getKey()}:")
        ->expectsOutputToContain('0 brand theme(s) created, 2 stylesheet(s) checked, 2 failed')
        ->assertSuccessful();

    expect($fineTheme->refresh()->css)->not->toBeNull();
});
