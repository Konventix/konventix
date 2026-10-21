<?php

declare(strict_types=1);

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Slots\ConsoleSlots;
use Konventix\Platform\Slots\SlotRegistry;
use Spatie\Permission\PermissionRegistrar;

/**
 * A console page asks a slot's contributions with the brand of the row it
 * shows in context (ADR-0003 point 3; F3c, D-RES-04): the admin host resolves
 * no brand, and a brand outside the console scope reads as none. A
 * contribution whose props say `available: false` has withdrawn for this
 * viewer and is not handed to the page.
 */
function consoleSlotsScope(): array
{
    [$operator, $admin] = operatorWithAdmin();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'slots-a']);
    $other = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'slots-foreign']);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    test()->actingAs($admin);
    app(ConsoleScope::class)->resolve($operator, $admin);

    return [$brand, $other];
}

it('asks the registry inside the brand of the row, with the context, and cuts each entry down to what the page gets', function (): void {
    [$brand] = consoleSlotsScope();
    app(SlotRegistry::class)->add(
        slot: 'test.console.slot',
        module: 'platform',
        component: 'platform/Probe',
        props: static fn (array $context): array => [
            'context' => $context,
            'brand' => app(BrandContext::class)->id(),
        ],
        order: 5,
    );

    expect(app(ConsoleSlots::class)->for('test.console.slot', $brand->getKey(), ['eventId' => 'e1']))->toBe([[
        'module' => 'platform',
        'component' => 'platform/Probe',
        'props' => ['context' => ['eventId' => 'e1'], 'brand' => $brand->getKey()],
    ]]);

    // The ambient brand is what it was before: the admin host has none.
    expect(app(BrandContext::class)->current())->toBeNull();
});

it('drops a contribution that withdrew for this viewer and keeps every other', function (): void {
    [$brand] = consoleSlotsScope();
    $slots = app(SlotRegistry::class);
    $slots->add(slot: 'test.withdraw.slot', module: 'platform', component: 'platform/Gone', props: ['available' => false], order: 1);
    $slots->add(slot: 'test.withdraw.slot', module: 'platform', component: 'platform/Here', props: ['available' => true], order: 2);
    $slots->add(slot: 'test.withdraw.slot', module: 'platform', component: 'platform/Silent', props: ['label' => 'no word on it'], order: 3);
    $slots->add(slot: 'test.withdraw.slot', module: 'platform', component: 'platform/Falsy', props: ['available' => 0], order: 4);

    $components = array_column(app(ConsoleSlots::class)->for('test.withdraw.slot', $brand->getKey()), 'component');

    // Only the word `false` withdraws; a falsy value that is not it is a prop like any other.
    expect($components)->toBe(['platform/Here', 'platform/Silent', 'platform/Falsy']);
});

it('answers nothing, and runs no contribution, for a brand outside the console scope', function (): void {
    [, $foreign] = consoleSlotsScope();
    $ran = false;
    app(SlotRegistry::class)->add(
        slot: 'test.foreign.slot',
        module: 'platform',
        component: 'platform/Probe',
        props: static function () use (&$ran): array {
            $ran = true;

            return [];
        },
    );

    expect(app(ConsoleSlots::class)->for('test.foreign.slot', $foreign->getKey()))->toBe([])
        ->and(app(ConsoleSlots::class)->for('test.foreign.slot', 'no-such-brand'))->toBe([])
        ->and($ran)->toBeFalse();
});
