<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Registration\Queries\EntryConditionsQuery;
use Konventix\Registration\Queries\MyRegistrationsQuery;
use Konventix\Registration\Queries\QuotasAdminQuery;
use Konventix\Registration\Queries\RegistrationsQuery;
use Konventix\Registration\Queries\RegistrationTypesAdminQuery;
use Spatie\Permission\PermissionRegistrar;

/**
 * Registration's navigation entries name the Query of their page (ADR-0015,
 * umbrella §4.3, addendum §2.5): visible with that Query's capability — the
 * same capability the old `permission:` named — and hidden without.
 *
 * Helper prefixed with the module: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function registrationNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'registration' && $item->url === $url);
}

it('names the page Query of every Registration entry and no permission', function (string $url, string $query): void {
    $entry = registrationNavigationEntry($url);

    expect($entry->query)->toBe($query)
        ->and($entry->permission)->toBeNull();
})->with([
    'registrations' => ['/admin/registrations', RegistrationsQuery::class],
    'registration types' => ['/admin/registration-types', RegistrationTypesAdminQuery::class],
    'entry conditions' => ['/admin/entry-conditions', EntryConditionsQuery::class],
    'quotas' => ['/admin/quotas', QuotasAdminQuery::class],
    'my registrations' => ['/my/registrations', MyRegistrationsQuery::class],
]);

it('offers a console entry with the capability its old permission named and hides it without', function (string $url, string $capability): void {
    $this->withBrand();
    [$operator, $holder] = registrationTypeOperator(['platform.access-admin', $capability]);
    $nobody = User::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $entry = registrationNavigationEntry($url);

    $this->actingAs($holder);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();

    $this->actingAs($nobody);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();
})->with([
    'registrations' => ['/admin/registrations', 'registration.view-registrations'],
    'registration types' => ['/admin/registration-types', 'registration.manage-registration-types'],
    'entry conditions' => ['/admin/entry-conditions', 'registration.manage-entry-conditions'],
    'quotas' => ['/admin/quotas', 'registration.manage-quotas'],
]);

it('shows the Registration Desk only "Registrations" of the four console entries, as before', function (): void {
    $brand = $this->withBrand();
    $desk = brandConsoleUser($brand, [
        'platform.access-admin',
        'registration.view-registrations',
        'registration.approve-registrations',
        'registration.reject-registrations',
        'registration.cancel-registrations',
        'registration.verify-entry-conditions',
        'registration.export-registrations',
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($brand->getKey());
    $this->actingAs($desk);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->canQuery(registrationNavigationEntry('/admin/registrations')->query))->toBeTrue()
        ->and($dispatcher->canQuery(registrationNavigationEntry('/admin/registration-types')->query))->toBeFalse()
        ->and($dispatcher->canQuery(registrationNavigationEntry('/admin/entry-conditions')->query))->toBeFalse()
        ->and($dispatcher->canQuery(registrationNavigationEntry('/admin/quotas')->query))->toBeFalse();
});

it('offers "My registrations" to every signed-in person and to nobody signed out', function (): void {
    $entry = registrationNavigationEntry('/my/registrations');

    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();

    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();
});
