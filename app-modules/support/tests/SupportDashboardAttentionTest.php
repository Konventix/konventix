<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;

/**
 * Support's lines in the dashboard's "needs attention" list (#504,
 * addendum §7): open requests and the unseen ones with the age of the
 * oldest, read through SupportRequestsQuery — so a brand user's list holds
 * only what their queue holds, and a person without `support.view-requests`
 * is offered nothing. The clock stands at 2026-10-17 12:00 UTC.
 */
function supportAttentionRequest(SupportRequestState $state, string $createdAt, ?Brand $brand = null): SupportRequest
{
    test()->travelTo(CarbonImmutable::parse($createdAt, 'UTC'));
    $factory = SupportRequest::factory()->inState($state);
    $request = ($brand === null ? $factory : $factory->filedOnBrand($brand->getKey()))->create();
    test()->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));

    return $request;
}

/**
 * @param  list<array<string, mixed>>  $items
 * @return array<string, array<string, mixed>>
 */
function supportAttentionByKey(array $items): array
{
    return collect($items)->keyBy('key')->all();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'att-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'att-b', 'name' => 'Brand B']);
});

it('lists the unseen requests with the oldest\'s age first, then every open one, for an operator reader', function (): void {
    [, $reader] = dashboardConsoleOperator(['support.view-requests'], 'admin.dash-support.test');
    supportAttentionRequest(SupportRequestState::Received, '2026-10-15 09:00:00', $this->a);
    supportAttentionRequest(SupportRequestState::Received, '2026-10-16 18:00:00', $this->b);
    supportAttentionRequest(SupportRequestState::Seen, '2026-10-14 10:00:00', $this->a);
    supportAttentionRequest(SupportRequestState::InProgress, '2026-10-13 10:00:00');
    supportAttentionRequest(SupportRequestState::Resolved, '2026-10-01 10:00:00', $this->a);

    $items = dashboardAttentionFor($reader, 'admin.dash-support.test');

    expect(collect($items)->pluck('key')->all())->toBe(['support.unseen', 'support.open'])
        ->and($items[0])->toBe([
            'key' => 'support.unseen',
            'label' => 'Unseen support requests',
            'count' => 2,
            'oldestAt' => '2026-10-15T09:00:00+00:00',
            'url' => '/admin/support-requests?state=received&sort=created_at&dir=asc',
            'severity' => 'warning',
        ])
        ->and($items[1])->toBe([
            'key' => 'support.open',
            'label' => 'Open support requests',
            'count' => 4,
            'oldestAt' => null,
            'url' => '/admin/support-requests',
            'severity' => 'info',
        ]);
});

it('counts only the picked brand\'s requests when one brand is selected', function (): void {
    [, $reader] = dashboardConsoleOperator(['support.view-requests'], 'admin.dash-support.test');
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 08:00:00', $this->a);
    supportAttentionRequest(SupportRequestState::Seen, '2026-10-16 08:00:00', $this->a);
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 09:00:00', $this->b);
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 10:00:00');

    $items = supportAttentionByKey(dashboardAttentionFor($reader, 'admin.dash-support.test', [ConsoleSelection::SESSION_BRAND => $this->a->getKey()]));

    expect($items['support.unseen']['count'])->toBe(1)
        ->and($items['support.unseen']['oldestAt'])->toBe('2026-10-17T08:00:00+00:00')
        ->and($items['support.open']['count'])->toBe(2);
});

it('keeps a brand user to the requests of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-support.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'support.view-requests']);
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 08:00:00', $this->a);
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 09:00:00', $this->b);
    supportAttentionRequest(SupportRequestState::InProgress, '2026-10-16 09:00:00', $this->b);

    $items = supportAttentionByKey(dashboardAttentionFor($user, 'admin.dash-support.test'));

    expect($items['support.unseen']['count'])->toBe(1)
        ->and($items['support.open']['count'])->toBe(1);
});

it('counts a brand user\'s own console report like the queue does', function (): void {
    dashboardConsoleOperator([], 'admin.dash-support.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'support.view-requests']);
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 08:00:00', $this->a);
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 09:00:00', $this->b);
    SupportRequest::factory()->inState(SupportRequestState::Received)->create([
        'filed_on_brand_id' => null,
        'user_id' => $user->getKey(),
    ]);
    SupportRequest::factory()->inState(SupportRequestState::Received)->create(['filed_on_brand_id' => null]);

    $items = supportAttentionByKey(dashboardAttentionFor($user, 'admin.dash-support.test'));

    // Brand A's request plus the user's own console report; neither brand B's
    // nor somebody else's console report. The queue shows the same two.
    expect($items['support.unseen']['count'])->toBe(2)
        ->and($items['support.open']['count'])->toBe(2);
});

it('calls the unseen line a warning only once the oldest has waited a day', function (): void {
    [, $reader] = dashboardConsoleOperator(['support.view-requests'], 'admin.dash-support.test');
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 10:00:00', $this->a);

    $items = supportAttentionByKey(dashboardAttentionFor($reader, 'admin.dash-support.test'));

    expect($items['support.unseen']['severity'])->toBe('info');
});

it('says nothing when no request is open', function (): void {
    [, $reader] = dashboardConsoleOperator(['support.view-requests'], 'admin.dash-support.test');
    supportAttentionRequest(SupportRequestState::Resolved, '2026-10-10 10:00:00', $this->a);
    supportAttentionRequest(SupportRequestState::WontFix, '2026-10-11 10:00:00', $this->b);

    expect(dashboardAttentionFor($reader, 'admin.dash-support.test'))->toBe([]);
});

it('offers no support line to a console user without the view capability', function (): void {
    [, $user] = dashboardConsoleOperator([], 'admin.dash-support.test');
    supportAttentionRequest(SupportRequestState::Received, '2026-10-17 08:00:00', $this->a);

    $this->actingAs($user)->get('http://admin.dash-support.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('attentionOffered', false));
    app()->forgetScopedInstances();

    expect(dashboardAttentionFor($user, 'admin.dash-support.test'))->toBe([]);
});
