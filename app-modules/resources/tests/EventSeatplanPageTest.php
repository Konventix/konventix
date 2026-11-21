<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Models\Event;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * #815: an event's published seat plans on a page of their own, linked from a
 * match page with the match's players ringed. The page carries the block's own
 * props and the handles to ring — nothing the plan's block does not show
 * anywhere — and the match page's slot links to it only while a plan exists.
 */
beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();

    $this->brand = $this->withBrand();
    $this->activateModule('resources', $this->brand);
    $this->event = Event::factory()->published()->create([
        'slug' => 'kon-fest',
        'starts_at' => '2026-11-20 17:00:00',
        'ends_at' => '2026-11-22 13:00:00',
    ]);
    $this->eventId = (string) $this->event->getKey();

    seatingProjectWindow($this->eventId, (string) $this->brand->getKey(), '2026-11-20 17:00:00', '2026-11-22 13:00:00');
    seatingListPublicly($this->eventId, (string) $this->brand->getKey());

    $this->type = seatingCategory($this->eventId);
    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));
});

it('shows the published plans of a running event with the handles to ring, dropping what is not a handle', function (): void {
    ['plan' => $plan] = seatingPublishedPlan($this->eventId, $this->type);

    $this->get("/events/{$this->eventId}/seatplan?highlight=".rawurlencode('KarlA,big.coda,<script>,KarlA,x'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('seating/EventSeatplan')
            ->has('plans', 1)
            ->where('plans.0.found', true)
            ->where('plans.0.planName', $plan->name)
            ->where('plans.0.planUrl', "/seatplans/{$this->eventId}/{$plan->id}")
            ->missing('plans.0.document')
            ->where('highlightHandles', ['KarlA', 'big.coda']));
});

it('keeps at most twenty handles', function (): void {
    seatingPublishedPlan($this->eventId, $this->type);
    $handles = array_map(static fn (int $i): string => 'player'.$i, range(1, 30));

    $this->get("/events/{$this->eventId}/seatplan?highlight=".implode(',', $handles))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('highlightHandles', array_slice($handles, 0, 20)));
});

it('answers 404 without a published plan, for an unlisted event and for a made-up id', function (): void {
    $this->get("/events/{$this->eventId}/seatplan")->assertNotFound();

    $this->get('/events/01JNOTANEVENT0000000000000/seatplan')->assertNotFound();
});

it('links a match page to the plan with the handles while a plan is published, and not before', function (): void {
    // The registry remembers a closure's answer per request and context, so
    // the two asks differ in their handles.
    $slot = fn (array $handles): array => app(SlotRegistry::class)
        ->for('competition.match.seats', ['eventId' => $this->eventId, 'handles' => $handles])
        ->firstWhere('component', 'resources/MatchSeatplanLink')['props'];

    expect($slot(['KarlA']))->toBe(['url' => null, 'count' => 0]);

    seatingPublishedPlan($this->eventId, $this->type);

    expect($slot(['KarlA', 'big.coda']))->toBe([
        'url' => "/events/{$this->eventId}/seatplan?highlight=KarlA%2Cbig.coda",
        'count' => 2,
    ]);
});
