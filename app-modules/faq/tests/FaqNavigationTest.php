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

    expect($entry->query)->toBe(FaqCategoriesQuery::class)
        ->and($entry->permission)->toBeNull();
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
