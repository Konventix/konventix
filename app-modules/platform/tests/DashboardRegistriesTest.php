<?php

declare(strict_types=1);

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Tests\Fixtures\Dashboard\DiagnosticsFixtureQuery;
use Konventix\Platform\Tests\Fixtures\Dashboard\FixedAttentionProvider;

/**
 * The two boot-time registries of the console dashboards (#503): what a
 * registration may say, and how the attention list gates and orders.
 */
it('refuses a card with an unknown zone, a query that is not one, or a key used twice', function (): void {
    expect(fn () => new DashboardCard(key: 'x', module: 'platform', zone: 'sidebar', component: 'c', endpoint: 'admin.dashboard', query: DiagnosticsFixtureQuery::class))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DashboardCard(key: 'x', module: 'platform', zone: DashboardCard::ZONE_TRENDS, component: 'c', endpoint: 'admin.dashboard', query: Brand::class))
        ->toThrow(InvalidArgumentException::class);

    $cards = new DashboardCards;
    $card = new DashboardCard(key: 'x', module: 'platform', zone: DashboardCard::ZONE_TRENDS, component: 'c', endpoint: 'admin.dashboard', query: DiagnosticsFixtureQuery::class);
    $cards->add($card);

    expect(fn () => $cards->add($card))->toThrow(InvalidArgumentException::class)
        ->and($card->isLive())->toBeFalse()
        ->and((new DashboardCard(key: 'y', module: 'platform', zone: DashboardCard::ZONE_NEXT_EVENT, component: 'c', endpoint: 'admin.dashboard', query: DiagnosticsFixtureQuery::class))->isLive())->toBeTrue();
});

it('refuses an attention item of an unknown severity', function (): void {
    new AttentionItem(key: 'x', label: 'X', count: 1, oldestAt: null, url: '/admin', severity: 'urgent');
})->throws(InvalidArgumentException::class);

it('offers a provider of a switchable module only while the module is on for a selected brand', function (): void {
    $brand = Brand::factory()->create(['slug' => 'reg-gallery']);
    $registry = new AttentionRegistry;
    $registry->add(new FixedAttentionProvider([new AttentionItem(key: 'g', label: 'G', count: 1, oldestAt: null, url: '/admin')], 'gallery'));
    $system = Actor::system('dashboard:test');

    expect($registry->providersFor($system, [$brand->getKey()]))->toBe([])
        ->and($registry->itemsFor($system, [$brand->getKey()]))->toBe([]);

    $this->activateModule('gallery', $brand);
    app()->forgetScopedInstances();

    expect($registry->itemsFor($system, [$brand->getKey()]))->toHaveCount(1);
});

it('puts warnings first, keeps registration order otherwise, and drops items with nothing to do', function (): void {
    $brand = Brand::factory()->create(['slug' => 'reg-order']);
    $registry = new AttentionRegistry;
    $registry->add(new FixedAttentionProvider([
        new AttentionItem(key: 'first', label: 'First', count: 3, oldestAt: null, url: '/admin/1'),
        new AttentionItem(key: 'empty', label: 'Empty', count: 0, oldestAt: null, url: '/admin/0'),
    ]));
    $registry->add(new FixedAttentionProvider([
        new AttentionItem(key: 'urgent', label: 'Urgent', count: 1, oldestAt: null, url: '/admin/2', severity: AttentionItem::SEVERITY_WARNING),
        new AttentionItem(key: 'second', label: 'Second', count: 2, oldestAt: null, url: '/admin/3'),
    ]));

    expect(array_map(fn (AttentionItem $item): string => $item->key, $registry->itemsFor(Actor::system('dashboard:test'), [$brand->getKey()])))
        ->toBe(['urgent', 'first', 'second']);
});
