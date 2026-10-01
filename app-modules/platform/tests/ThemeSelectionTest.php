<?php

declare(strict_types=1);

use Konventix\Platform\Actions\EnsureBrandTheme;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeSelectionResolver;

/**
 * D-THM-08: a brand page carries the brand's selectable themes — the brand
 * theme first, then the catalogue themes it offers in its order — the
 * default and the generation, identical for every visitor of the brand.
 */
it('offers the brand theme first, then the offered catalogue themes in the brand order', function (): void {
    $brand = Brand::factory()->create();
    $own = app(EnsureBrandTheme::class)->handle($brand);
    $retro = themeCompiledCatalogue('Retro 90s');
    $pixel = themeCompiledCatalogue('Pixelart');
    $brand->forceFill(['offered_theme_ids' => [$pixel->getKey(), $retro->getKey()], 'theme_generation' => 3])->save();

    $selection = app(ThemeSelectionResolver::class)->forBrand($brand, null);

    expect(array_map(fn ($option) => $option->id, $selection->options))->toBe([$own->getKey(), $pixel->getKey(), $retro->getKey()])
        ->and($selection->options[0]->kind)->toBe('brand')
        ->and($selection->options[1]->url)->toBe($pixel->stylesheetUrl())
        ->and($selection->defaultThemeId)->toBe($own->getKey())
        ->and($selection->generation)->toBe(3)
        ->and($selection->choice)->toBeNull();
});

it('reads the selectable themes without their stylesheet bytes', function (): void {
    $brand = Brand::factory()->create();
    app(EnsureBrandTheme::class)->handle($brand);

    // Every brand page runs this query; the bytes reach a browser through
    // the stylesheet URL, never through the page (ADR-0074).
    $themes = app(ThemeSelectionResolver::class)->selectableThemes($brand);

    expect($themes)->toHaveCount(1)
        ->and(array_key_exists('css', $themes->first()->getAttributes()))->toBeFalse()
        ->and($themes->first()->stylesheetUrl())->not->toBeNull();
});

it('falls back to the brand theme when the stored default is not selectable', function (): void {
    $brand = Brand::factory()->create();
    $own = app(EnsureBrandTheme::class)->handle($brand);
    $notOffered = themeCompiledCatalogue('Halloween');
    $brand->forceFill(['default_theme_id' => $notOffered->getKey()])->save();

    expect(app(ThemeSelectionResolver::class)->forBrand($brand, null)->defaultThemeId)->toBe($own->getKey());
});

it('leaves out themes that have no stylesheet yet, and answers null when none is left', function (): void {
    $brand = Brand::factory()->create();
    $uncompiled = Theme::factory()->create();
    $brand->forceFill(['offered_theme_ids' => [$uncompiled->getKey()]])->save();

    expect(app(ThemeSelectionResolver::class)->forBrand($brand, null))->toBeNull();
});

it('answers null without a resolved brand, which is the admin host', function (): void {
    app(BrandContext::class)->forget();

    expect(app(ThemeSelectionResolver::class)->forRequest(null))->toBeNull();
});

it('shares the selection with every page of the brand', function (): void {
    $brand = $this->withBrand();
    $own = app(EnsureBrandTheme::class)->handle($brand);

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('themeSelection.defaultThemeId', $own->getKey())
            ->where('themeSelection.options.0.url', $own->stylesheetUrl()));
});
