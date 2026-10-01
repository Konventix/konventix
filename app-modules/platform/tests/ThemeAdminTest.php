<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Data\ThemeShapeData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;

/**
 * ADR-0008 (BFSG contrast validation, refuse not warn) + ADR-0029 (admin
 * host). `operatorWithThemeAdmin()` lives in tests/Helpers.php since
 * ThemeImportExportTest calls it too (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('shows the theme editor with the token catalog and the brand current tokens', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    $brand->update(['theme_tokens' => ['accent' => 'hsl(210 90% 45%)']]);

    $this->actingAs($admin)
        ->get("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/themes/Edit')
            ->where('brand.id', $brand->getKey())
            ->where('document.tokens.accent', 'hsl(210 90% 45%)')
            ->has('document.shape.controls')
            ->where('document.fonts.heading', null)
            ->where('catalog.maxRadius', 24)
            ->has('catalog.shapeDefaults')
            ->has('catalog.groups')
            ->has('catalog.contrastPairs'));
});

it('saves valid tokens and they render on the brand host', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => [
                'accent' => 'hsl(210 90% 45%)',
                'on-accent' => '#ffffff',
            ],
        ])
        ->assertRedirect();

    expect($brand->refresh()->theme_tokens)->toBe([
        'accent' => 'hsl(210 90% 45%)',
        'on-accent' => '#ffffff',
    ]);

    $theme = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail();

    // Derivation: the two overrides in TokenCatalog order, nothing else.
    expect((string) Storage::disk('media')->get((string) $theme->css_path))
        ->toContain("html:root{--accent:hsl(210 90% 45%);--on-accent:#ffffff}\n");

    $this->get('http://theme-brand.test/')
        ->assertOk()
        ->assertSee((string) $theme->stylesheetUrl(), false)
        ->assertDontSee('konventix-brand-tokens');
});

it('rejects unknown token names', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => ['not-a-real-token' => 'hsl(0 0% 0%)'],
        ])
        ->assertSessionHasErrors('tokens');

    expect($brand->refresh()->theme_tokens)->toBe([]);
});

it('rejects values that are not recognized CSS colors', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => ['accent' => 'not-a-color'],
        ])
        ->assertSessionHasErrors('tokens.accent');

    expect($brand->refresh()->theme_tokens)->toBe([]);
});

it('refuses a save whose contrast falls below the BFSG 4.5:1 minimum, naming the pair', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();

    $response = $this->actingAs($admin)
        ->from("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme")
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            // White text on white surface: 1:1, nowhere near 4.5:1.
            'tokens' => [
                'text' => '#ffffff',
                'surface' => '#ffffff',
            ],
        ]);

    $response->assertSessionHasErrors('tokens');
    expect(session('errors')->get('tokens')[0])
        ->toContain('text')
        ->toContain('surface')
        ->toContain('1.00:1');

    expect($brand->refresh()->theme_tokens)->toBe([]);
});

it('does not refuse a save that never touches a pair the platform defaults already fail', function (): void {
    // The guard only judges pairs the save actually touches. That began as a
    // workaround — the platform's own light defaults failed three pairs, so
    // checking everything would have refused every save — and slice 15b fixed
    // those defaults in both schemes. It stays as a scoping rule: this Action
    // answers for the combinations an operator chose, and the platform palette
    // answers for itself in BrandDarkThemeTest.
    [, $admin, $brand] = operatorWithThemeAdmin();

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => ['accent' => 'hsl(210 90% 30%)', 'on-accent' => '#ffffff'],
        ])
        ->assertSessionDoesntHaveErrors('tokens')
        ->assertRedirect();
});

it('403s the editor for an authenticated admin without platform.manage-brand-theme', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin(['platform.access-admin']);

    $this->actingAs($admin)
        ->get("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme")
        ->assertForbidden();

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => ['accent' => 'hsl(0 0% 0%)'],
        ])
        ->assertForbidden();
});

it('saves a shape from the editor and compiles it into the theme file', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();

    $shape = ThemeShapeData::defaults()->toArray();
    $shape['controls']['radius'] = 0;
    $shape['controls']['shadow'] = 'hard';

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => [],
            'darkTokens' => [],
            'shape' => $shape,
            'fonts' => ['heading' => null, 'body' => null],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $theme = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail();

    // Derivation: radius 0 ≠ 6, and a hard shadow with the controls'
    // default offsets 2/2 in the `text` token, which also reaches flat
    // controls (plan "Resolved" 22); nothing else differs.
    expect((string) Storage::disk('media')->get((string) $theme->css_path))
        ->toContain("html:root{--controls-radius:0px;--controls-shadow:2px 2px 0 0 var(--text);--controls-flat-shadow:2px 2px 0 0 var(--text)}\n");
});

it('refuses an out-of-range shape from the editor under its field', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();

    $shape = ThemeShapeData::defaults()->toArray();
    $shape['overlays']['borderWidth'] = 9;

    $this->actingAs($admin)
        ->from("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme")
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => [],
            'darkTokens' => [],
            'shape' => $shape,
            'fonts' => ['heading' => null, 'body' => null],
        ])
        ->assertSessionHasErrors('shape.overlays.borderWidth');

    expect(Theme::query()->brandThemeOf((string) $brand->getKey())->exists())->toBeFalse();
});

it('hands the editor the font list', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    $font = ThemeFont::factory()->create(['family' => 'VT323']);

    $this->actingAs($admin)
        ->get("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('fonts.0.family', 'VT323')
            ->where('fonts.0.url', $font->fileUrl()));
});

it('saves a heading font and writes its faces into the theme file', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    $font = ThemeFont::factory()->create(['family' => 'VT323']);

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme", [
            'tokens' => [],
            'darkTokens' => [],
            'shape' => ThemeShapeData::defaults()->toArray(),
            'fonts' => ['heading' => 'VT323', 'body' => null],
        ])
        ->assertSessionHasNoErrors();

    $theme = Theme::query()->brandThemeOf((string) $brand->getKey())->firstOrFail();
    $css = (string) Storage::disk('media')->get((string) $theme->css_path);

    // Derivation: one file, weight 400, style normal (ThemeFontFactory);
    // the heading font falls back to the body font.
    expect($css)->toContain('@font-face{font-family:"VT323";font-style:normal;font-weight:400;font-display:swap;src:url("'.$font->fileUrl().'") format("woff2")}')
        ->toContain('--heading-font:"VT323", var(--body-font)');
});
