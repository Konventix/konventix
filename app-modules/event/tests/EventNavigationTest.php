<?php

declare(strict_types=1);

use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Event\Queries\VenuesAdminQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Spatie\Permission\PermissionRegistrar;

/**
 * Event's admin navigation entries name the Query of their page (ADR-0015,
 * umbrella §4.3, addendum §3.4): visible with that Query's capability, the
 * same capability the old `permission:` named, hidden without. The public
 * "Events" entry stays permission-less.
 *
 * Helper prefixed with the module: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function eventNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'event' && $item->url === $url);
}

it('names the page Query of each admin entry and no permission', function (string $url, string $query): void {
    $entry = eventNavigationEntry($url);

    expect($entry->query)->toBe($query)
        ->and($entry->permission)->toBeNull();
})->with([
    'events' => ['/admin/events', EventsAdminQuery::class],
    'venues' => ['/admin/venues', VenuesAdminQuery::class],
]);

it('keeps the public Events entry permission-less', function (): void {
    $entry = eventNavigationEntry('/events');

    expect($entry->query)->toBeNull()->and($entry->permission)->toBeNull();
});

it('offers an admin entry with the capability its old permission named and hides it without', function (string $url, string $capability): void {
    $this->withBrand();
    [$operator, $holder] = eventsAdminOperator(['platform.access-admin', $capability]);
    $nobody = User::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $entry = eventNavigationEntry($url);

    $this->actingAs($holder);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();

    $this->actingAs($nobody);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();
})->with([
    'events' => ['/admin/events', 'event.view-events'],
    'venues' => ['/admin/venues', 'event.view-venues'],
]);
