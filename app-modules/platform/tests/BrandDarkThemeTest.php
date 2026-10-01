<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ContrastRatio;
use Konventix\Platform\Theming\ThemeStylesheet;
use Konventix\Platform\Theming\TokenCatalog;
use Spatie\Permission\PermissionRegistrar;

/**
 * Per-brand dark-mode token overrides (ADR-0008 backlog).
 *
 * `theme_tokens` was one map applied to `:root` regardless of colour scheme,
 * so a brand that set a dark accent got it in light mode too and could say
 * nothing at all about `.dark`. The dark map is a second column rather than a
 * reshaping of the first: every existing brand row keeps meaning exactly what
 * it meant, which for a colour palette is worth more than the tidier
 * `{light, dark}` shape.
 *
 * Helper named apart from ThemeAdminTest's — Pest helpers are process-global
 * across every module's test files (.ai/rules/tests.md).
 *
 * @return array{0: User, 1: Brand}
 */
function operatorWithDarkThemeAdmin(): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.darktheme.test'])->save();

    $brand = Brand::factory()->withDomain('dark-brand.test')->create();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    $capabilities = ['platform.access-admin', 'platform.manage-brand-theme'];

    foreach ($capabilities as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Dark Theme Tester',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($capabilities);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$admin, $brand];
}

/**
 * The brand theme's compiled file (ADR-0074) — where the brand's light and
 * dark maps now land, as `html:root` and `html:root.dark` blocks.
 */
function brandThemeFileOf(Brand $brand): string
{
    $theme = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail();

    return (string) Storage::disk('media')->get((string) $theme->css_path);
}

beforeEach(function (): void {
    Storage::fake('media');
});

it('saves a dark map alongside the light one and compiles both', function (): void {
    [$admin, $brand] = operatorWithDarkThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => ['accent' => 'hsl(210 90% 35%)', 'on-accent' => '#ffffff'],
            'darkTokens' => ['accent' => 'hsl(210 90% 70%)', 'on-accent' => '#000000'],
        ])
        ->assertRedirect();

    expect($brand->refresh()->theme_tokens)->toBe(['accent' => 'hsl(210 90% 35%)', 'on-accent' => '#ffffff'])
        ->and($brand->theme_tokens_dark)->toBe(['accent' => 'hsl(210 90% 70%)', 'on-accent' => '#000000']);

    // The light map lands on `html:root`, the dark one on `html:root.dark`,
    // so the two cannot fight over the same declaration.
    $css = brandThemeFileOf($brand);

    expect(ThemeStylesheet::declarationsIn($css, ThemeStylesheet::LIGHT_SELECTOR))->toBe(['accent' => 'hsl(210 90% 35%)', 'on-accent' => '#ffffff'])
        ->and(ThemeStylesheet::declarationsIn($css, ThemeStylesheet::DARK_SELECTOR))->toBe(['accent' => 'hsl(210 90% 70%)', 'on-accent' => '#000000']);
});

it('loads the theme after the application stylesheet, and wins the cascade by specificity anyway', function (): void {
    // The bug this pinned (0.8.1): a brand block above @vite lost to
    // app.css's equally specific `:root`. The theme link still comes after
    // the stylesheet, and the file's `html:root` selectors (specificity 0,1,1)
    // beat app.css's `:root` and `.dark` (0,1,0) wherever Vite puts its
    // styles (plan "Resolved" 9).
    [$admin, $brand] = operatorWithDarkThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => ['accent' => 'hsl(210 90% 35%)', 'on-accent' => '#ffffff'],
            'darkTokens' => [],
        ])
        ->assertRedirect();

    $html = (string) $this->get('http://dark-brand.test/')->assertOk()->getContent();

    preg_match_all('/<link[^>]+rel="stylesheet"[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE);
    $application = array_values(array_filter($matches[0], fn (array $match): bool => ! str_contains($match[0], 'id="konventix-theme"')));
    $stylesheet = $application === [] ? false : (int) end($application)[1];
    $theme = strpos($html, '<link rel="stylesheet" id="konventix-theme"');

    expect($stylesheet)->not->toBeFalse('the page has to load the application stylesheet')
        ->and($theme)->not->toBeFalse('the theme link has to be rendered')
        ->and($theme)->toBeGreaterThan($stylesheet)
        ->and(brandThemeFileOf($brand))->toContain(ThemeStylesheet::LIGHT_SELECTOR.'{');

    // The console keeps its fixed look (D-THM-10): no theme link, no loader.
    $this->actingAs($admin)
        ->get("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme")
        ->assertOk()
        ->assertDontSee('id="konventix-theme"', escape: false)
        ->assertDontSee('konventix-theme-selection');
});

it('leaves the dark map empty when a brand only themes the light one', function (): void {
    [$admin, $brand] = operatorWithDarkThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => ['accent' => 'hsl(210 90% 35%)', 'on-accent' => '#ffffff'],
            'darkTokens' => [],
        ])
        ->assertRedirect();

    expect($brand->refresh()->theme_tokens_dark)->toBe([]);

    // Nothing to say about dark, so nothing is said: no dark block rather
    // than an empty one.
    expect(brandThemeFileOf($brand))->toContain(ThemeStylesheet::LIGHT_SELECTOR.'{')
        ->not->toContain(ThemeStylesheet::DARK_SELECTOR);
});

/**
 * The contrast guard has to judge each map against its OWN defaults. A dark
 * accent is meant to be light — measured against the light defaults it would
 * look like a failure, and measured the other way a genuine dark failure would
 * pass unnoticed.
 */
it('judges the dark map against the dark defaults, not the light ones', function (): void {
    [$admin, $brand] = operatorWithDarkThemeAdmin();

    $response = $this->actingAs($admin)
        ->from("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme")
        ->put("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => [],
            // Near-black text on the dark surface: unreadable in dark mode,
            // and it is only the dark defaults that reveal it.
            'darkTokens' => ['text' => 'hsl(0 0% 6%)'],
        ]);

    $response->assertSessionHasErrors('darkTokens');
    expect(session('errors')->get('darkTokens')[0])->toContain('dark');

    // Refused, so nothing was written at all — the column is still null rather
    // than an empty map.
    expect($brand->refresh()->darkThemeTokens())->toBe([]);
});

it('accepts a dark override that only makes sense in dark mode', function (): void {
    [$admin, $brand] = operatorWithDarkThemeAdmin();

    // Nearly white text — a failure on a light surface, correct on a dark one.
    $this->actingAs($admin)
        ->put("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => [],
            'darkTokens' => ['text' => 'hsl(0 0% 97%)'],
        ])
        ->assertRedirect();

    expect($brand->refresh()->theme_tokens_dark)->toBe(['text' => 'hsl(0 0% 97%)']);
});

it('still rejects unknown token names in the dark map', function (): void {
    [$admin, $brand] = operatorWithDarkThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => [],
            'darkTokens' => ['not-a-real-token' => 'hsl(0 0% 0%)'],
        ])
        ->assertSessionHasErrors('darkTokens');
});

it('hands the editor both of the brand maps', function (): void {
    [$admin, $brand] = operatorWithDarkThemeAdmin();
    $brand->update([
        'theme_tokens' => ['accent' => 'hsl(210 90% 35%)'],
        'theme_tokens_dark' => ['accent' => 'hsl(210 90% 70%)'],
    ]);

    $this->actingAs($admin)
        ->get("http://admin.darktheme.test/admin/brands/{$brand->getKey()}/theme")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('document.tokens.accent', 'hsl(210 90% 35%)')
            ->where('document.darkTokens.accent', 'hsl(210 90% 70%)'));
});

/**
 * ADR-0008 applies to the platform's own palette, not only to what a brand
 * types. Dark `danger-contrast` on `danger` sat at 3.62:1 until this slice —
 * found by turning the contrast guard on the dark defaults for the first time.
 */
it('ships platform defaults that pass BFSG in both colour schemes', function (): void {
    foreach (['light' => TokenCatalog::lightDefaults(), 'dark' => TokenCatalog::darkDefaults()] as $mode => $defaults) {
        foreach (TokenCatalog::contrastPairs() as $pair) {
            $ratio = ContrastRatio::ratio($defaults[$pair['text']], $defaults[$pair['surface']]);

            expect($ratio)->toBeGreaterThanOrEqual(
                4.5,
                sprintf('%s: %s on %s is %.2f:1', $mode, $pair['text'], $pair['surface'], $ratio),
            );
        }
    }
});
