<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Actions\CreateCatalogueTheme;
use Konventix\Platform\Actions\EnsureBrandTheme;
use Konventix\Platform\Data\BrandThemeExportData;
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Models\Theme;

/**
 * The console's theme catalogue (D-THM-04, spec §4): operator-only, and a
 * brand theme can never be reached through it (Review Focus 4).
 */
const THEME_CATALOGUE_ADMIN_CAPABILITIES = ['platform.access-admin', 'platform.manage-theme-catalogue'];

beforeEach(function (): void {
    Storage::fake('media');
});

function catalogueAdminTheme(string $name): Theme
{
    return app(CreateCatalogueTheme::class)->handle(CatalogueThemeData::validateAndCreate([
        'name' => $name,
        'tokens' => ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'],
        'darkTokens' => [],
    ]), null);
}

it('lists the catalogue with how many brands offer each theme or default to it', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);
    $retro = catalogueAdminTheme('Retro 90s');
    catalogueAdminTheme('Halloween');
    $brand->forceFill(['offered_theme_ids' => [$retro->getKey()], 'default_theme_id' => $retro->getKey()])->save();

    $this->actingAs($admin)
        ->get('http://admin.theme.test/admin/theme-catalogue')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/theme-catalogue/Index')
            // Derivation: ordered by name — Halloween before Retro 90s.
            ->where('themes.0.name', 'Halloween')
            ->where('themes.0.offeredBy', 0)
            ->where('themes.1.name', 'Retro 90s')
            ->where('themes.1.offeredBy', 1)
            ->where('themes.1.defaultFor', 1));
});

it('creates a theme from the editor and opens it', function (): void {
    [, $admin] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);

    $this->actingAs($admin)
        ->get('http://admin.theme.test/admin/theme-catalogue/create')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/theme-catalogue/Edit')
            ->where('theme', null)
            ->has('catalog.shapeDefaults')
            ->has('fonts'));

    $response = $this->actingAs($admin)
        ->post('http://admin.theme.test/admin/theme-catalogue', [
            'name' => 'Pixelart',
            'tokens' => ['accent' => 'hsl(120 60% 25%)', 'on-accent' => 'hsl(0 0% 100%)'],
            'darkTokens' => [],
        ])
        ->assertSessionHasNoErrors();

    $theme = Theme::query()->catalogue()->sole();

    $response->assertRedirect("http://admin.theme.test/admin/theme-catalogue/{$theme->getKey()}/edit");

    expect($theme->name)->toBe('Pixelart')
        ->and($theme->created_by_user_id)->toBe((string) $admin->getKey());
});

it('updates, duplicates and exports a theme', function (): void {
    [, $admin] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);
    $theme = catalogueAdminTheme('Retro 90s');

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/theme-catalogue/{$theme->getKey()}", [
            'name' => 'Retro 95',
            'tokens' => ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'],
            'darkTokens' => [],
        ])
        ->assertSessionHasNoErrors();

    expect($theme->refresh()->name)->toBe('Retro 95');

    $this->actingAs($admin)
        ->post("http://admin.theme.test/admin/theme-catalogue/{$theme->getKey()}/duplicate")
        ->assertSessionHasNoErrors();

    expect(Theme::query()->catalogue()->pluck('name')->sort()->values()->all())->toBe(['Copy of Retro 95', 'Retro 95']);

    $download = $this->actingAs($admin)
        ->get("http://admin.theme.test/admin/theme-catalogue/{$theme->getKey()}/export")
        ->assertOk()
        ->assertDownload('retro-95-theme.json');

    expect(json_decode($download->streamedContent(), true)['name'])->toBe('Retro 95');
});

it('imports a v2 file as a new catalogue theme named after the fallback', function (): void {
    [, $admin] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);

    $file = UploadedFile::fake()->createWithContent('theme.json', (string) json_encode([
        'format' => BrandThemeExportData::FORMAT_V2,
        'tokens' => ['accent' => 'hsl(30 90% 30%)', 'on-accent' => 'hsl(0 0% 100%)'],
        'darkTokens' => [],
        'overrides' => ['accent', 'on-accent'],
        'darkOverrides' => [],
    ]));

    $this->actingAs($admin)
        ->post('http://admin.theme.test/admin/theme-catalogue/import', ['file' => $file])
        ->assertSessionHasNoErrors();

    $theme = Theme::query()->catalogue()->sole();

    expect($theme->name)->toBe('Imported theme')
        ->and($theme->document->tokens)->toEqualCanonicalizing(['accent' => 'hsl(30 90% 30%)', 'on-accent' => 'hsl(0 0% 100%)']);
});

it('refuses to delete a theme a brand offers, with the reason under theme', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);
    $theme = catalogueAdminTheme('Retro 90s');
    $brand->forceFill(['offered_theme_ids' => [$theme->getKey()]])->save();

    $this->actingAs($admin)
        ->delete("http://admin.theme.test/admin/theme-catalogue/{$theme->getKey()}")
        ->assertSessionHasErrors('theme');

    expect(Theme::query()->whereKey($theme->getKey())->exists())->toBeTrue();
});

it('never reaches a brand theme through the catalogue', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);
    $brandTheme = app(EnsureBrandTheme::class)->handle($brand);

    $this->actingAs($admin)
        ->get("http://admin.theme.test/admin/theme-catalogue/{$brandTheme->getKey()}/edit")
        ->assertNotFound();

    $this->actingAs($admin)
        ->delete("http://admin.theme.test/admin/theme-catalogue/{$brandTheme->getKey()}")
        ->assertNotFound();
});

it('403s the catalogue for a brand console user, even one who edits the brand theme', function (): void {
    [, , $brand] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-brand-theme']);

    $this->actingAs($brandUser)
        ->get('http://admin.theme.test/admin/theme-catalogue')
        ->assertForbidden();
});

it('403s every catalogue route for a brand console user', function (string $method, string $path): void {
    [, , $brand] = operatorWithThemeAdmin(THEME_CATALOGUE_ADMIN_CAPABILITIES);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-brand-theme']);
    $theme = catalogueAdminTheme('Retro 90s');

    $payload = [
        'name' => 'Hijacked',
        'tokens' => ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'],
        'darkTokens' => [],
    ];

    $this->actingAs($brandUser)
        ->{strtolower($method)}('http://admin.theme.test/admin/theme-catalogue'.str_replace('{theme}', (string) $theme->getKey(), $path), $payload)
        ->assertForbidden();

    // Nothing changed behind the 403.
    expect(Theme::query()->catalogue()->pluck('name')->all())->toBe(['Retro 90s']);
})->with([
    'create' => ['GET', '/create'],
    'store' => ['POST', ''],
    'edit' => ['GET', '/{theme}/edit'],
    'update' => ['PUT', '/{theme}'],
    'duplicate' => ['POST', '/{theme}/duplicate'],
    'destroy' => ['DELETE', '/{theme}'],
    'export' => ['GET', '/{theme}/export'],
    'import' => ['POST', '/import'],
]);
