<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\UsersAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Spatie\Permission\PermissionRegistrar;

/**
 * Identity's admin entries name the Query of their page (step-5 R66,
 * addendum §2.5): visible with that Query's capability, the capability the
 * old `permission:` named, hidden without.
 */
function identityNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'identity' && $item->url === $url);
}

it('names the page Query of the Users entry and no permission', function (): void {
    $entry = identityNavigationEntry('/admin/users');

    expect($entry->query)->toBe(UsersAdminQuery::class)
        ->and($entry->permission)->toBeNull();
});

it('names a Query, not a permission, on every Identity admin entry', function (): void {
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));
    $admin = collect($items)->filter(fn (NavigationItem $item): bool => $item->module === 'identity' && $item->area === NavigationItem::AREA_ADMIN);

    expect($admin)->not->toBeEmpty();

    foreach ($admin as $item) {
        expect($item->query)->not->toBeNull("{$item->url} names no Query")
            ->and($item->permission)->toBeNull("{$item->url} still names a permission");
    }
});

it('offers Users with view-users and hides it without', function (): void {
    [$operator, $holder] = identityConsoleAdmin(['platform.access-admin', 'identity.view-users']);
    $nobody = User::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    $this->actingAs($holder);
    expect(app(ActionDispatcher::class)->canQuery(UsersAdminQuery::class))->toBeTrue();

    $this->actingAs($nobody);
    expect(app(ActionDispatcher::class)->canQuery(UsersAdminQuery::class))->toBeFalse();
});
