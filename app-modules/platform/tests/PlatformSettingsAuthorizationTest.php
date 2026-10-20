<?php

declare(strict_types=1);

use Konventix\Platform\Actions\CreateBrand;
use Konventix\Platform\Actions\UpdateBrand;
use Konventix\Platform\Actions\UpdateBrandFeatures;
use Konventix\Platform\Actions\UpdateBrandMenu;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Actions\UpdateBrandStorageSettings;
use Konventix\Platform\Actions\UpdateFooterLinks;
use Konventix\Platform\Actions\UpdateOperatorSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Queries\BrandMenuQuery;
use Konventix\Platform\Queries\BrandsQuery;
use Konventix\Platform\Queries\FooterLinksQuery;
use Konventix\Platform\Queries\OperatorQuery;
use Konventix\Platform\Queries\StorageBrandsQuery;

/**
 * Step-5 R64/R66: Platform's brand and operator settings authorize on their
 * Actions; the console entries name the Query of their page. A denial is
 * refused at the capability, before any argument is read, so the Data
 * arguments of the denial cases can be null.
 */
function platformSettingsNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'platform' && $item->url === $url);
}

it('refuses each settings Action without its capability', function (string $action, Closure $arguments): void {
    platformAssertDenied($action, ...$arguments());
})->with([
    'create brand' => [CreateBrand::class, fn (): array => [instanceOperator(), null]],
    'update brand' => [UpdateBrand::class, fn (): array => [Brand::factory()->create(), null]],
    'modules' => [UpdateBrandModules::class, fn (): array => [Brand::factory()->create(), []]],
    'features' => [UpdateBrandFeatures::class, fn (): array => [Brand::factory()->create(), []]],
    'operator settings' => [UpdateOperatorSettings::class, fn (): array => [instanceOperator(), null]],
    'menu' => [UpdateBrandMenu::class, fn (): array => [instanceOperator(), null]],
    'storage' => [UpdateBrandStorageSettings::class, fn (): array => [(string) Brand::factory()->create()->getKey(), null]],
]);

it('refuses a brand user the operator\'s own footer', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $user = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-footer-links']);
    platformConsoleSignIn($operator, $user, $brand->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateFooterLinks::class, $operator, FooterLinksData::from(['brandId' => null, 'links' => []])))
        ->toThrow(AuthorizationDenied::class);
});

it('names the page Query of each settings entry and no permission', function (string $url, string $query): void {
    $entry = platformSettingsNavigationEntry($url);

    expect($entry->query)->toBe($query)
        ->and($entry->permission)->toBeNull();
})->with([
    'brands' => ['/admin/brands', BrandsQuery::class],
    'menu' => ['/admin/menu', BrandMenuQuery::class],
    'storage' => ['/admin/storage-settings', StorageBrandsQuery::class],
    'operator' => ['/admin/settings/operator', OperatorQuery::class],
    'footer' => ['/admin/settings/footer', FooterLinksQuery::class],
]);
