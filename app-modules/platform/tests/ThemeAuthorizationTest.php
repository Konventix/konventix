<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\ChooseTheme;
use Konventix\Platform\Actions\CreateCatalogueTheme;
use Konventix\Platform\Actions\DeleteCatalogueTheme;
use Konventix\Platform\Actions\DeleteThemeFont;
use Konventix\Platform\Actions\DuplicateTheme;
use Konventix\Platform\Actions\ResetBrandThemeChoices;
use Konventix\Platform\Actions\StoreThemeFont;
use Konventix\Platform\Actions\UpdateBrandTheme;
use Konventix\Platform\Actions\UpdateBrandThemeSettings;
use Konventix\Platform\Actions\UpdateCatalogueTheme;
use Konventix\Platform\Actions\UpdateThemeFont;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Queries\CatalogueThemesQuery;
use Konventix\Platform\Queries\ThemeFontsQuery;

/**
 * Step-5 R52/R64/R65: every theme operation authorizes; a member chooses a
 * theme only for themselves; the public stylesheet stays public.
 */
function themeAuthorizationNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'platform' && $item->url === $url);
}

it('refuses each theme Action without its capability', function (string $action, Closure $arguments): void {
    platformAssertDenied($action, ...$arguments());
})->with([
    'brand theme' => [UpdateBrandTheme::class, fn (): array => [Brand::factory()->create(), null]],
    'brand theme settings' => [UpdateBrandThemeSettings::class, fn (): array => [Brand::factory()->create(), null]],
    'reset choices' => [ResetBrandThemeChoices::class, fn (): array => [Brand::factory()->create(), null]],
    'create catalogue theme' => [CreateCatalogueTheme::class, fn (): array => [null, null]],
    'update catalogue theme' => [UpdateCatalogueTheme::class, fn (): array => [themeCompiledCatalogue('Denied A'), null]],
    'duplicate' => [DuplicateTheme::class, fn (): array => [themeCompiledCatalogue('Denied B'), null]],
    'delete catalogue theme' => [DeleteCatalogueTheme::class, fn (): array => [themeCompiledCatalogue('Denied C')]],
    'store font' => [StoreThemeFont::class, fn (): array => [null, null]],
    'update font' => [UpdateThemeFont::class, fn (): array => [ThemeFont::factory()->create(), null]],
    'delete font' => [DeleteThemeFont::class, fn (): array => [ThemeFont::factory()->create()]],
]);

it('lets a member choose a theme only for themselves', function (): void {
    $brand = $this->withBrand();
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => app(ActionDispatcher::class)->dispatch(ChooseTheme::class, $brand, (string) $member->getKey(), null))
        ->toThrow(AuthorizationDenied::class);

    app(ActionDispatcher::class)->dispatch(ChooseTheme::class, $brand, (string) $stranger->getKey(), null);
});

it('names the page Query of the Themes and Fonts entries and no permission', function (string $url, string $query): void {
    $entry = themeAuthorizationNavigationEntry($url);

    expect($entry->query)->toBe($query)
        ->and($entry->permission)->toBeNull();
})->with([
    'themes' => ['/admin/theme-catalogue', CatalogueThemesQuery::class],
    'fonts' => ['/admin/theme-fonts', ThemeFontsQuery::class],
]);

it('serves a compiled stylesheet to a guest without writing an audit row', function (): void {
    $this->withBrand();
    $theme = themeCompiledCatalogue('Public CSS');
    $before = DB::table('audit_log_entries')->count();

    $this->get(route('platform.themes.stylesheet', ['theme' => $theme->getKey(), 'hash' => $theme->css_hash]))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8');

    expect(DB::table('audit_log_entries')->count())->toBe($before);
});
