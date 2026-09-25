<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;

/**
 * D-CON-04: inside a brand user's console request the escape hatch means
 * "the brands they hold a role on"; for everyone else it still means
 * everything.
 */
function hatchFixture(): array
{
    [$operator, $admin] = operatorWithAdmin();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'hatch-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'hatch-b']);
    $foreign = Brand::factory()->create(['slug' => 'hatch-foreign', 'operator_id' => Operator::factory()]);

    foreach ([[$a, 2], [$b, 3], [$foreign, 4]] as [$brand, $count]) {
        for ($i = 0; $i < $count; $i++) {
            StaticPage::factory()->create(['brand_id' => $brand->getKey(), 'slug' => "p-{$brand->slug}-{$i}"]);
        }
    }

    return [$operator, $admin, $a, $b];
}

it('spans everything outside an operator request', function (): void {
    hatchFixture();

    expect(StaticPage::withoutBrandScope()->count())->toBe(9);
});

it('keeps spanning everything for an operator user', function (): void {
    [$operator, $admin] = hatchFixture();

    app(OperatorContext::class)->set($operator);
    app(ConsoleScope::class)->resolve($operator, $admin);

    expect(StaticPage::withoutBrandScope()->count())->toBe(9);
});

it('narrows to the held brand for a brand user', function (): void {
    [$operator, , $a] = hatchFixture();
    $user = brandConsoleUser($a);

    app(OperatorContext::class)->set($operator);
    app(ConsoleScope::class)->resolve($operator, $user);

    expect(StaticPage::withoutBrandScope()->count())->toBe(2);
});

it('does not narrow a guest or an unresolved scope on the admin host', function (): void {
    [$operator] = hatchFixture();

    app(OperatorContext::class)->set($operator);

    // Never resolved: a route on the admin host outside `routes/admin`.
    expect(app(ConsoleScope::class)->isResolved())->toBeFalse()
        ->and(StaticPage::withoutBrandScope()->count())->toBe(9);

    app(ConsoleScope::class)->resolve($operator, null);

    expect(StaticPage::withoutBrandScope()->count())->toBe(9);
});
