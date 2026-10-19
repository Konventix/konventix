<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceClaim;

/**
 * Resources' line in the dashboard's "needs attention" list (#524, addendum
 * §4): one item per event that has not ended and has seat claims without a
 * place — the number of claims (rows, as the unplaced page lists them), the
 * age of the oldest, a link to that page, a warning when the event starts
 * within seven days. Read through `UnplacedClaimsOverviewQuery`, so a person
 * without `resources.view-resources` is offered nothing. The clock stands at
 * 2026-10-17 12:00 UTC.
 */
function resourcesAttentionEvent(Brand $brand, string $name, string $startsAt, string $endsAt): string
{
    return seatingProjectWindow((string) Str::ulid(), (string) $brand->getKey(), $startsAt, $endsAt, 'UTC', $name)->event_id;
}

function resourcesAttentionClaim(string $eventId, ClaimState $state, string $createdAt): void
{
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [(string) Str::ulid()], 1, $state);
    ResourceClaim::withoutBrandScope()->whereKey($claim->id)->update(['created_at' => $createdAt]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'attn-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'attn-b', 'name' => 'Brand B']);
    $this->activateModule('resources', $this->a);
    $this->activateModule('resources', $this->b);
    $this->soon = resourcesAttentionEvent($this->a, 'Kon A 2026', '2026-10-20 08:00:00', '2026-10-22 16:00:00');
    $this->later = resourcesAttentionEvent($this->b, 'Kon B 2026', '2026-11-20 08:00:00', '2026-11-22 16:00:00');
    $this->over = resourcesAttentionEvent($this->a, 'Kon A 2025', '2026-10-10 08:00:00', '2026-10-12 16:00:00');
});

it('lists one item per open event, a warning first when it starts within a week, with the unplaced page as link', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-res.test');
    $this->withBrand($this->a);
    resourcesAttentionClaim($this->soon, ClaimState::Unplaced, '2026-10-15 09:00:00');
    resourcesAttentionClaim($this->soon, ClaimState::Unplaced, '2026-10-16 18:00:00');
    resourcesAttentionClaim($this->soon, ClaimState::Released, '2026-10-01 09:00:00');
    resourcesAttentionClaim($this->over, ClaimState::Unplaced, '2026-10-01 09:00:00');
    $this->withBrand($this->b);
    resourcesAttentionClaim($this->later, ClaimState::Unplaced, '2026-10-17 07:00:00');

    $items = dashboardAttentionFor($reader, 'admin.attn-res.test');

    expect($items)->toHaveCount(2)
        ->and($items[0])->toBe([
            'key' => "resources.unplaced.{$this->soon}",
            'label' => 'Seat claims without a place: Kon A 2026',
            'count' => 2,
            'oldestAt' => '2026-10-15T09:00:00+00:00',
            'url' => "/admin/events/{$this->soon}/seating/unplaced",
            'severity' => 'warning',
        ])
        ->and($items[1])->toBe([
            'key' => "resources.unplaced.{$this->later}",
            'label' => 'Seat claims without a place: Kon B 2026',
            'count' => 1,
            'oldestAt' => '2026-10-17T07:00:00+00:00',
            'url' => "/admin/events/{$this->later}/seating/unplaced",
            'severity' => 'info',
        ]);
});

it('treats a running event as starting within a week', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-res.test');
    $running = resourcesAttentionEvent($this->a, 'Kon A Live', '2026-10-16 08:00:00', '2026-10-18 16:00:00');
    $this->withBrand($this->a);
    resourcesAttentionClaim($running, ClaimState::Unplaced, '2026-10-16 09:00:00');

    $items = dashboardAttentionFor($reader, 'admin.attn-res.test');

    expect($items)->toHaveCount(1)
        ->and($items[0]['severity'])->toBe('warning');
});

it('keeps an event that starts later than a week at info', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-res.test');
    $edge = resourcesAttentionEvent($this->a, 'Kon A Edge', '2026-10-24 12:00:00', '2026-10-25 16:00:00');
    $beyond = resourcesAttentionEvent($this->a, 'Kon A Beyond', '2026-10-24 12:00:01', '2026-10-25 16:00:00');
    $this->withBrand($this->a);
    resourcesAttentionClaim($edge, ClaimState::Unplaced, '2026-10-16 09:00:00');
    resourcesAttentionClaim($beyond, ClaimState::Unplaced, '2026-10-16 09:00:00');

    $items = collect(dashboardAttentionFor($reader, 'admin.attn-res.test'))->keyBy('key');

    expect($items["resources.unplaced.{$edge}"]['severity'])->toBe('warning')
        ->and($items["resources.unplaced.{$beyond}"]['severity'])->toBe('info');
});

it('reads one brand when a brand is picked', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-res.test');
    $this->withBrand($this->a);
    resourcesAttentionClaim($this->soon, ClaimState::Unplaced, '2026-10-15 09:00:00');
    $this->withBrand($this->b);
    resourcesAttentionClaim($this->later, ClaimState::Unplaced, '2026-10-17 07:00:00');

    $items = dashboardAttentionFor($reader, 'admin.attn-res.test', [ConsoleSelection::SESSION_BRAND => $this->b->getKey()]);

    expect(collect($items)->pluck('key')->all())->toBe(["resources.unplaced.{$this->later}"]);
});

it('keeps a brand user to the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.attn-res.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'resources.view-resources']);
    $this->withBrand($this->a);
    resourcesAttentionClaim($this->soon, ClaimState::Unplaced, '2026-10-15 09:00:00');
    $this->withBrand($this->b);
    resourcesAttentionClaim($this->later, ClaimState::Unplaced, '2026-10-17 07:00:00');

    $items = dashboardAttentionFor($user, 'admin.attn-res.test');

    expect(collect($items)->pluck('key')->all())->toBe(["resources.unplaced.{$this->soon}"]);
});

it('says nothing when no event has a claim without a place', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-res.test');
    $this->withBrand($this->a);
    resourcesAttentionClaim($this->soon, ClaimState::Released, '2026-10-15 09:00:00');
    resourcesAttentionClaim($this->over, ClaimState::Unplaced, '2026-10-01 09:00:00');

    expect(dashboardAttentionFor($reader, 'admin.attn-res.test'))->toBe([]);
});

it('offers no seating line to a console user without the view capability', function (): void {
    [, $user] = dashboardConsoleOperator([], 'admin.attn-res.test');
    $this->withBrand($this->a);
    resourcesAttentionClaim($this->soon, ClaimState::Unplaced, '2026-10-15 09:00:00');

    $this->actingAs($user)->get('http://admin.attn-res.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('attentionOffered', false));
    app()->forgetScopedInstances();

    expect(dashboardAttentionFor($user, 'admin.attn-res.test'))->toBe([]);
});
