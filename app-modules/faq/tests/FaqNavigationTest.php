<?php

declare(strict_types=1);

use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Spatie\Permission\PermissionRegistrar;

/**
 * FAQ's console entry names the Query of its page (ADR-0015, umbrella §4.3):
 * visible with that Query's capability, hidden without.
 */
function faqNavigationEntry(): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'faq' && $item->area === NavigationItem::AREA_ADMIN);
}

it('names the categories query and no permission', function (): void {
    $entry = faqNavigationEntry();

    expect($entry->query)->toBe(FaqCategoriesQuery::class);
});

it('is offered to a person who may manage entries and hidden from one who may not', function (): void {
    $brand = $this->withBrand();
    [$operator, $editor] = faqConsoleOperator($brand);
    $viewer = User::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $entry = faqNavigationEntry();

    $this->actingAs($editor);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();

    $this->actingAs($viewer);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();
});

/**
 * The sidebar labels a group by running its key through the catalog, and a key
 * made of the module directory ("faq") has no line in either language, so the
 * console showed "Faq". The entry names the group "help" instead, whose key
 * ("Help") the catalog already translates.
 */
it('sits in the Help group of the console sidebar rather than one named after the module', function (): void {
    $entry = faqNavigationEntry();
    $serialised = $entry->toArray();

    expect($entry->group)->toBe('help')
        ->and($serialised['group'])->toBe('help')
        // The group is only a heading; the module gate still follows the module.
        ->and($serialised['module'])->toBe('faq')
        ->and($serialised['url'])->toBe('/admin/faq');
});

it('has a German heading for the group and for the entry', function (): void {
    app()->setLocale('de');

    expect(__('Help'))->toBe('Hilfe')
        ->and(__(faqNavigationEntry()->label))->toBe('Hilfe/FAQ');
});
