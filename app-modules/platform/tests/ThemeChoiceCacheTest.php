<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\ChooseTheme;
use Konventix\Platform\Actions\ResetBrandThemeChoices;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Theming\ThemeSelectionResolver;

beforeEach(function (): void {
    Storage::fake('media');
    config(['cache.stores.brand-theme' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-theme']);
});

function themeChoiceCacheSelected(Brand $brand, string $userId): ?string
{
    app()->forgetScopedInstances();
    app(BrandContext::class)->set($brand);

    return app(ThemeSelectionResolver::class)->forRequest($userId)?->choice?->themeId;
}

it('reads a member theme choice from the cache once warm', function (): void {
    $brand = $this->withBrand();
    [, [$catalogue]] = themeBrandOffering($brand, 'Choice catalogue');
    $user = User::factory()->create();
    $themeId = (string) $catalogue->getKey();
    app(ChooseTheme::class)->handle($brand, (string) $user->getKey(), $themeId);

    expect(themeChoiceCacheSelected($brand, (string) $user->getKey()))->toBe($themeId);

    $queries = queryBudgetQueries(function () use ($brand, $user): void {
        app(BrandContext::class)->set($brand);
        app(ThemeSelectionResolver::class)->forRequest((string) $user->getKey());
    });
    expect(implode("\n", $queries))->not->toContain('user_theme_choices');
});

it('shows a new choice and a cleared choice on the next request', function (): void {
    $brand = $this->withBrand();
    [, [$catalogue]] = themeBrandOffering($brand, 'Choice catalogue');
    $user = User::factory()->create();
    $id = (string) $user->getKey();
    $themeId = (string) $catalogue->getKey();

    expect(themeChoiceCacheSelected($brand, $id))->toBeNull();

    app(ChooseTheme::class)->handle($brand, $id, $themeId);
    expect(themeChoiceCacheSelected($brand, $id))->toBe($themeId);

    app(ChooseTheme::class)->handle($brand, $id, null);
    expect(themeChoiceCacheSelected($brand, $id))->toBeNull();
});

it('drops every cached choice of the brand when the choices are reset', function (): void {
    $brand = $this->withBrand();
    [, [$catalogue]] = themeBrandOffering($brand, 'Choice catalogue');
    $user = User::factory()->create();
    $id = (string) $user->getKey();
    $themeId = (string) $catalogue->getKey();
    app(ChooseTheme::class)->handle($brand, $id, $themeId);
    expect(themeChoiceCacheSelected($brand, $id))->toBe($themeId);

    app(ResetBrandThemeChoices::class)->handle($brand->refresh(), null);

    expect(themeChoiceCacheSelected($brand, $id))->toBeNull();
});
