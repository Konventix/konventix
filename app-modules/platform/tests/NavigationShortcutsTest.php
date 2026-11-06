<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-SRC-12, #677: each console menu entry declares its own `g` + letter, and
 * the shell is only ever handed the letters of entries the person can see,
 * because `visible()` has already filtered the list the letters ride on.
 */
function shortcutOperator(array $permissions = ['platform.access-admin']): User
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.shortcuts.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Shortcut Tester', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $admin;
}

/** @return array<string, string> shortcut => label of the entries the console page was handed */
function shortcutsOnPage(mixed $test, User $admin): array
{
    $found = [];

    $test->actingAs($admin)
        ->get('http://admin.shortcuts.test/admin')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$found): void {
            foreach ($page->toArray()['props']['admin']['navigation'] as $entry) {
                if ($entry['shortcut'] !== null) {
                    $found[$entry['shortcut']] = $entry['label'];
                }
            }
        });

    return $found;
}

it('has no shortcut unless the entry declares one', function (): void {
    $plain = new NavigationItem(module: 'platform', label: 'Brands', url: '/admin/brands');
    $keyed = new NavigationItem(module: 'event', label: 'Events', url: '/admin/events', shortcut: 'e');

    expect($plain->toArray())->toMatchArray(['shortcut' => null])
        ->and($keyed->toArray())->toMatchArray(['shortcut' => 'e']);
});

it('refuses a shortcut that is not one lowercase letter', function (string $shortcut): void {
    new NavigationItem(module: 'platform', label: 'Brands', url: '/admin/brands', shortcut: $shortcut);
})->with(['', 'E', 'ee', '1', '?', ' '])->throws(InvalidArgumentException::class);

it('gives no two console entries the same letter', function (): void {
    $letters = app(NavigationRegistry::class)->all()
        ->filter(fn (NavigationItem $item): bool => $item->area === NavigationItem::AREA_ADMIN && $item->shortcut !== null)
        ->groupBy('shortcut')
        ->filter(fn ($items): bool => $items->count() > 1)
        ->map(fn ($items): string => $items->pluck('label')->implode(', '));

    expect($letters->all())->toBe([]);
});

it('declares the letters the operator asked for', function (): void {
    $byLetter = app(NavigationRegistry::class)->all()
        ->filter(fn (NavigationItem $item): bool => $item->area === NavigationItem::AREA_ADMIN && $item->shortcut !== null)
        ->mapWithKeys(fn (NavigationItem $item): array => [$item->shortcut => $item->url]);

    $asked = [
        'd' => '/admin',
        'e' => '/admin/events',
        'o' => '/admin/orders',
        'c' => '/admin/competitions',
        'u' => '/admin/users',
        'n' => '/admin/content',
        's' => '/admin/staffing',
        'r' => '/admin/registrations',
        // #726
        'm' => '/admin/messages',
        'g' => '/admin/game-ops/servers',
        'h' => '/admin/support-requests',
        't' => '/admin/registration-types',
        'p' => '/admin/galleries',
        'i' => '/admin/products',
        'l' => '/admin/seating/plan',
        'k' => '/admin/coupons',
        'v' => '/admin/venues',
        'b' => '/admin/brands',
        'a' => '/admin/audit',
        'q' => '/'.config('horizon.path'),
    ];

    expect($byLetter->only(array_keys($asked))->all())->toEqual($asked);
});

it('hands the shell only the letters of entries the person can see', function (): void {
    $found = shortcutsOnPage($this, shortcutOperator());

    // The dashboard needs no capability of its own; Users, Orders and the rest need theirs.
    expect($found)->toHaveKey('d')
        ->and($found)->not->toHaveKey('u')
        ->and($found)->not->toHaveKey('o')
        ->and($found)->not->toHaveKey('e');
});

it('drops the letter of an entry that has nothing to show for this request', function (): void {
    app(NavigationRegistry::class)->add(
        new NavigationItem(module: 'platform', label: 'Shown key', url: '/admin/shown', area: NavigationItem::AREA_ADMIN, shortcut: 'y', visible: fn (): bool => true),
        new NavigationItem(module: 'platform', label: 'Hidden key', url: '/admin/hidden', area: NavigationItem::AREA_ADMIN, shortcut: 'z', visible: fn (): bool => false),
    );

    $found = shortcutsOnPage($this, shortcutOperator());

    expect($found)->toHaveKey('y')->and($found)->not->toHaveKey('z');
});
