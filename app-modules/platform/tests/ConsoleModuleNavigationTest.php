<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * The console navigation gates a gateable module's admin entry on the
 * console's brands (#420): the admin host resolves no brand (ADR-0029), so
 * the entry asks for the selected brand, or for any brand in scope when
 * nothing is selected. Non-gateable modules and operator-level pages keep
 * their entry whatever is switched on.
 */

/**
 * A fresh request's view of the console navigation: scoped bindings are
 * forgotten first, the way Octane does between requests, so the memoised
 * answer of the previous call cannot leak into this one.
 *
 * @return list<string>
 */
function consoleModuleNavigationLabels(Operator $operator, ?string $selectedBrandId = null): array
{
    app()->forgetScopedInstances();
    app(ConsoleScope::class)->resolve($operator, null);
    session()->put(ConsoleSelection::SESSION_BRAND, $selectedBrandId);

    return array_values(app(NavigationRegistry::class)
        ->visible(NavigationItem::AREA_ADMIN)
        ->pluck('label')
        ->intersect(['Probe shifts', 'Probe profile', 'Probe tokens'])
        ->values()
        ->all());
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    $this->alpha = Brand::factory()->create(['operator_id' => $this->operator->getKey(), 'slug' => 'nav-alpha', 'name' => 'Alpha']);
    $this->beta = Brand::factory()->create(['operator_id' => $this->operator->getKey(), 'slug' => 'nav-beta', 'name' => 'Beta']);

    app(NavigationRegistry::class)->add(
        new NavigationItem(module: 'staffing', label: 'Probe shifts', url: '/admin/probe-shifts', area: NavigationItem::AREA_ADMIN),
        new NavigationItem(module: 'identity', label: 'Probe profile', url: '/admin/probe-profile', area: NavigationItem::AREA_ADMIN),
        new NavigationItem(module: 'staffing', label: 'Probe tokens', url: '/admin/probe-tokens', area: NavigationItem::AREA_ADMIN, operatorLevel: true),
    );
});

it('hides a gateable module\'s admin entry while the module is off for every brand in scope', function (): void {
    expect(consoleModuleNavigationLabels($this->operator))->toEqualCanonicalizing(['Probe profile', 'Probe tokens']);

    $this->activateModule('staffing', $this->beta);

    expect(consoleModuleNavigationLabels($this->operator))->toEqualCanonicalizing(['Probe shifts', 'Probe profile', 'Probe tokens']);
});

it('asks the selected brand when the console selection names one', function (): void {
    $this->activateModule('staffing', $this->beta);

    expect(consoleModuleNavigationLabels($this->operator, (string) $this->alpha->getKey()))->not->toContain('Probe shifts')
        ->and(consoleModuleNavigationLabels($this->operator, (string) $this->beta->getKey()))->toContain('Probe shifts');
});

it('ignores a selection outside the console scope', function (): void {
    $this->activateModule('staffing', $this->beta);
    $foreign = Brand::factory()->create(['slug' => 'nav-foreign', 'operator_id' => Operator::factory()]);

    expect(consoleModuleNavigationLabels($this->operator, (string) $foreign->getKey()))->toContain('Probe shifts');
});
