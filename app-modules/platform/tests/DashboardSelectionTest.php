<?php

declare(strict_types=1);

use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Which brands the dashboard reads and in which zone (#503, addendum §7):
 * the console pick narrowed to the reach, "All brands" for an operator user
 * without a pick, the shared zone or UTC.
 *
 * @param  array<string, string>  $zones
 */
function dashboardSelectionZones(array $zones, string $otherwise = 'Europe/Berlin'): void
{
    app()->instance(BrandTimezones::class, new readonly class($zones, $otherwise) implements BrandTimezones
    {
        /** @param  array<string, string>  $zones */
        public function __construct(private array $zones, private string $otherwise) {}

        public function for(string $brandId): string
        {
            return $this->zones[$brandId] ?? $this->otherwise;
        }
    });
}

it('reads every brand in reach without a pick, and only the picked brand with one', function (): void {
    [$operator, $user] = dashboardConsoleOperator([], 'admin.dash-selection.test');
    $a = Brand::factory()->create(['slug' => 'sel-a']);
    $b = Brand::factory()->create(['slug' => 'sel-b']);
    app(ConsoleScope::class)->resolve($operator, $user);

    $selection = new DashboardSelection;

    expect($selection->brandIds())->toBe(app(ConsoleScope::class)->brandIds())
        ->and($selection->brandIds())->toContain($a->getKey(), $b->getKey())
        ->and($selection->isAllBrands())->toBeTrue();

    session()->put(ConsoleSelection::SESSION_BRAND, $a->getKey());

    expect($selection->brandIds())->toBe([$a->getKey()])
        ->and($selection->isAllBrands())->toBeFalse();
});

it('falls back to the reach when the pick is a brand outside it', function (): void {
    [$operator, $user] = dashboardConsoleOperator([], 'admin.dash-selection.test');
    $stranger = Operator::factory()->create();
    $stranger->forceFill(['admin_host' => 'admin.sel-stranger.test'])->save();
    $foreign = Brand::factory()->create(['slug' => 'sel-foreign', 'operator_id' => $stranger->getKey()]);
    app(ConsoleScope::class)->resolve($operator, $user);
    session()->put(ConsoleSelection::SESSION_BRAND, $foreign->getKey());

    $selection = new DashboardSelection;

    expect($selection->brandIds())->not->toContain($foreign->getKey())
        ->and($selection->brandIds())->toBe(app(ConsoleScope::class)->brandIds())
        ->and($selection->isAllBrands())->toBeTrue();
});

it('keeps a brand user to the brand they work in', function (): void {
    $operator = instanceOperator();
    $a = Brand::factory()->create(['slug' => 'sel-own']);
    Brand::factory()->create(['slug' => 'sel-sibling']);
    $user = brandConsoleUser($a);
    $scope = app(ConsoleScope::class);
    $scope->resolve($operator, $user);
    $scope->activate($a->getKey());
    session()->put(ConsoleSelection::SESSION_BRAND, $a->getKey());

    $selection = new DashboardSelection;

    expect($selection->brandIds())->toBe([$a->getKey()])
        ->and($selection->isAllBrands())->toBeFalse();
});

it('uses the picked brand\'s zone, the zone all selected brands share, and UTC otherwise', function (): void {
    [$operator, $user] = dashboardConsoleOperator([], 'admin.dash-selection.test');
    $a = Brand::factory()->create(['slug' => 'sel-zone-a']);
    app(ConsoleScope::class)->resolve($operator, $user);

    dashboardSelectionZones([$a->getKey() => 'America/New_York']);
    session()->put(ConsoleSelection::SESSION_BRAND, $a->getKey());
    expect((new DashboardSelection)->timezone())->toBe('America/New_York');

    session()->forget(ConsoleSelection::SESSION_BRAND);
    dashboardSelectionZones([]);
    expect((new DashboardSelection)->timezone())->toBe('Europe/Berlin');

    dashboardSelectionZones([$a->getKey() => 'America/New_York']);
    expect((new DashboardSelection)->timezone())->toBe('UTC');
});
