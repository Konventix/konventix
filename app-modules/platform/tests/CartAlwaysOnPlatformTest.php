<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;

/**
 * ADR-0080: the shop and the cart stop being a per-brand feature, so the two
 * things the feature middleware and the feature-keyed navigation entry did
 * for them become their own Platform mechanisms — "a brand must be resolved"
 * (`ensure-brand`) and "show this entry when it has something to show"
 * (`NavigationItem::$visible`).
 *
 * Helper names prefixed `cartAlwaysOn*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
it('404s a route behind ensure-brand on a host without a brand and serves it on a brand host', function (): void {
    $brand = Brand::factory()->create()->refresh();
    $brand->domains()->create(['host' => 'ensure-brand.test', 'is_primary' => true]);

    Route::middleware(['web', 'ensure-brand'])
        ->get('/ensure-brand-probe', fn (): string => 'ok');

    $this->get('http://no-brand-here.test/ensure-brand-probe')->assertNotFound();
    $this->get('http://ensure-brand.test/ensure-brand-probe')->assertOk()->assertSee('ok');
});

it('hides a navigation item whose visible closure answers false and shows it once it answers true', function (): void {
    $this->withBrand();
    $show = false;

    $registry = app(NavigationRegistry::class);
    $registry->add(new NavigationItem(
        module: 'platform',
        label: 'Visibility Probe',
        url: '/visibility-probe',
        visible: function () use (&$show): bool {
            return $show;
        },
    ));

    expect($registry->visible()->pluck('label')->contains('Visibility Probe'))->toBeFalse();

    $show = true;

    expect($registry->visible()->pluck('label')->contains('Visibility Probe'))->toBeTrue();
});

it('shows a navigation item without a visible closure exactly as before', function (): void {
    $this->withBrand();

    $registry = app(NavigationRegistry::class);
    $registry->add(new NavigationItem(module: 'platform', label: 'Plain Probe', url: '/plain-probe'));

    expect($registry->visible()->pluck('label')->contains('Plain Probe'))->toBeTrue();
});
