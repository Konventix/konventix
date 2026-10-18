<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Tests\Fixtures\Dashboard\DiagnosticsFixtureQuery;
use Konventix\Platform\Tests\Fixtures\Dashboard\FixedAttentionProvider;
use Konventix\Platform\Tests\Fixtures\Dashboard\ThrowingAttentionProvider;

/**
 * The console start page as a dashboard (#503): the period it reads, the
 * cards a person may read, and the attention list as a deferred prop with
 * its failure guard. Today's counts, brand name and slots stay pinned by
 * AdminDashboardSlotTest.
 */
function adminDashboardFixtureCard(string $module = 'platform'): DashboardCard
{
    return new DashboardCard(
        key: "fixture.{$module}",
        module: $module,
        zone: DashboardCard::ZONE_TRENDS,
        component: 'platform/FixtureCard',
        endpoint: 'admin.dashboard',
        query: DiagnosticsFixtureQuery::class,
        order: 10,
    );
}

it('sends the period, the last 30 days unless the query string asks for another', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    [, $user] = dashboardConsoleOperator([], 'admin.dashboard.test');

    $this->actingAs($user)->get('http://admin.dashboard.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Dashboard')
            ->where('period.key', '30d')
            ->where('period.preset', '30d')
            ->where('period.bucket', 'day')
            ->where('period.from', '2026-09-18')
            ->where('period.to', '2026-10-17')
            ->where('period.timezone', 'UTC'));
    app()->forgetScopedInstances();

    $this->actingAs($user)->get('http://admin.dashboard.test/admin?period=12m')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('period.key', '12m')->where('period.bucket', 'week'));
    app()->forgetScopedInstances();

    $this->actingAs($user)->get('http://admin.dashboard.test/admin?period=custom&from=2026-10-01&to=2026-09-01')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('period.key', '30d'));
});

it('offers a registered card only to a person whose card query capability holds', function (): void {
    app(DashboardCards::class)->add(adminDashboardFixtureCard());
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], 'admin.dashboard.test');
    [, $other] = dashboardConsoleOperator([], 'admin.dashboard.test');

    $this->actingAs($reader)->get('http://admin.dashboard.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'fixture.platform'
                && $card['url'] === '/admin'
                && $card['zone'] === 'trends'
                && $card['component'] === 'platform/FixtureCard'
                && $card['live'] === false,
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dashboard.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'fixture.platform')));
});

it('offers a card of a switchable module only while the module is on for a selected brand', function (): void {
    app(DashboardCards::class)->add(adminDashboardFixtureCard('gallery'));
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], 'admin.dashboard.test');
    $brand = Brand::factory()->create(['slug' => 'dash-gallery']);

    $this->actingAs($reader)->get('http://admin.dashboard.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'fixture.gallery')));
    app()->forgetScopedInstances();

    $this->activateModule('gallery', $brand);

    $this->actingAs($reader)->get('http://admin.dashboard.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains('key', 'fixture.gallery')));
});

it('defers the attention list and fills it on the partial reload', function (): void {
    app(AttentionRegistry::class)->add(new FixedAttentionProvider([
        new AttentionItem(key: 'fixture.waiting', label: 'Waiting', count: 2, oldestAt: CarbonImmutable::parse('2026-10-16 08:00:00', 'UTC'), url: '/admin/x'),
        new AttentionItem(key: 'fixture.overdue', label: 'Overdue', count: 1, oldestAt: null, url: '/admin/y', severity: AttentionItem::SEVERITY_WARNING),
        new AttentionItem(key: 'fixture.none', label: 'Nothing', count: 0, oldestAt: null, url: '/admin/z'),
    ]));
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], 'admin.dashboard.test');

    $page = $this->actingAs($reader)->get('http://admin.dashboard.test/admin')->assertOk()->viewData('page');
    app()->forgetScopedInstances();

    expect($page['props'])->not->toHaveKey('attention')
        ->and($page['props']['attentionOffered'])->toBeTrue()
        ->and($page['deferredProps']['default'] ?? [])->toContain('attention');

    $items = dashboardAttentionFor($reader, 'admin.dashboard.test');

    expect(collect($items)->pluck('key')->all())->toBe(['fixture.overdue', 'fixture.waiting'])
        ->and($items[1])->toBe([
            'key' => 'fixture.waiting',
            'label' => 'Waiting',
            'count' => 2,
            'oldestAt' => '2026-10-16T08:00:00+00:00',
            'url' => '/admin/x',
            'severity' => 'info',
        ]);
});

it('keeps the attention list when one provider throws, and reports the failure', function (): void {
    Exceptions::fake();
    $registry = app(AttentionRegistry::class);
    $registry->add(new ThrowingAttentionProvider);
    $registry->add(new FixedAttentionProvider([new AttentionItem(key: 'fixture.kept', label: 'Kept', count: 1, oldestAt: null, url: '/admin/k')]));
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], 'admin.dashboard.test');

    expect(collect(dashboardAttentionFor($reader, 'admin.dashboard.test'))->pluck('key')->all())->toBe(['fixture.kept']);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Attention fixture failed.');
});

it('offers no attention list to a person who may run none of the providers\' queries', function (): void {
    app(AttentionRegistry::class)->add(new FixedAttentionProvider([new AttentionItem(key: 'fixture.hidden', label: 'Hidden', count: 1, oldestAt: null, url: '/admin/h')]));
    [, $user] = dashboardConsoleOperator([], 'admin.dashboard.test');

    $this->actingAs($user)->get('http://admin.dashboard.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('attentionOffered', false)->where('attention', []));
    app()->forgetScopedInstances();

    expect(dashboardAttentionFor($user, 'admin.dashboard.test'))->toBe([]);
});
