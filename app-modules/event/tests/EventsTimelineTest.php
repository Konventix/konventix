<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Event\Dashboard\EventsTimeline;
use Konventix\Event\Models\Event;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\TimelineEvent;
use Konventix\Platform\Models\Brand;

/**
 * Event's answer to the dashboard's event questions (ADR-0015 step 2 R10),
 * over real `events` rows. "Now" is 2026-11-20 12:00 UTC. In November
 * Berlin is UTC+1, Los Angeles UTC-8 and Auckland UTC+13 — the three zones
 * prove that ends and starts are compared as instants, not as the
 * wall-clock digits the table stores (ADR-0027).
 *
 * Helpers are prefixed `eventsTimeline`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function eventsTimelineNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC');
}

/**
 * An event of the current brand in `$state`, with wall-clock times in `$timezone`.
 *
 * @param  array<string, mixed>  $attributes
 */
function eventsTimelineEvent(string $state, string $startsAt, string $endsAt, string $timezone = 'Europe/Berlin', array $attributes = []): Event
{
    $factory = match ($state) {
        'draft' => Event::factory(),
        'announced' => Event::factory()->announced(),
        'published' => Event::factory()->published(),
        'running' => Event::factory()->running(),
        'concluded' => Event::factory()->concluded(),
        'archived' => Event::factory()->archived(),
        'cancelled' => Event::factory()->cancelled(),
    };

    return $factory->create([
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
        'timezone' => $timezone,
        ...$attributes,
    ]);
}

beforeEach(function (): void {
    $this->withBrand();
});

it('is what the container answers for the platform contract', function (): void {
    expect(app(EventTimeline::class))->toBeInstanceOf(EventsTimeline::class);
});

it('names the running event as next even when a published one ends sooner', function (): void {
    $running = eventsTimelineEvent('running', '2026-11-19 10:00:00', '2026-11-22 18:00:00');
    eventsTimelineEvent('published', '2026-11-20 14:00:00', '2026-11-20 20:00:00');

    $next = app(EventTimeline::class)->next($running->brand_id, eventsTimelineNow());

    expect($next)->toBeInstanceOf(TimelineEvent::class)
        ->and($next?->id)->toBe($running->id)
        ->and($next?->brandId)->toBe($running->brand_id)
        ->and($next?->name)->toBe($running->name)
        ->and($next?->running)->toBeTrue();
});

it('picks the running event with the earliest end when two run', function (): void {
    eventsTimelineEvent('running', '2026-11-19 10:00:00', '2026-11-23 18:00:00');
    $soonest = eventsTimelineEvent('running', '2026-11-19 10:00:00', '2026-11-21 18:00:00');

    expect(app(EventTimeline::class)->next($soonest->brand_id, eventsTimelineNow())?->id)->toBe($soonest->id);
});

it('otherwise names the published event with the earliest end that has not ended', function (): void {
    eventsTimelineEvent('published', '2026-11-18 10:00:00', '2026-11-19 18:00:00'); // ended yesterday
    eventsTimelineEvent('published', '2026-11-24 10:00:00', '2026-11-25 18:00:00');
    $soonest = eventsTimelineEvent('published', '2026-11-21 10:00:00', '2026-11-22 18:00:00');

    // Every other state ends sooner than `$soonest` and is never next.
    foreach (['draft', 'announced', 'concluded', 'archived', 'cancelled'] as $state) {
        eventsTimelineEvent($state, '2026-11-20 13:00:00', '2026-11-20 23:00:00');
    }

    $next = app(EventTimeline::class)->next($soonest->brand_id, eventsTimelineNow());

    expect($next?->id)->toBe($soonest->id)
        ->and($next?->running)->toBeFalse();
});

it('compares ends as instants in each event\'s own zone, not as wall-clock digits', function (): void {
    // 06:00 in Los Angeles is 14:00 UTC, two hours from now, although its
    // digits read earlier than noon.
    $losAngeles = eventsTimelineEvent('published', '2026-11-20 02:00:00', '2026-11-20 06:00:00', 'America/Los_Angeles');
    // 16:00 in Berlin is 15:00 UTC: later than Los Angeles' end.
    eventsTimelineEvent('published', '2026-11-20 13:00:00', '2026-11-20 16:00:00', 'Europe/Berlin');

    $next = app(EventTimeline::class)->next($losAngeles->brand_id, eventsTimelineNow());

    expect($next?->id)->toBe($losAngeles->id)
        ->and($next?->startsAt->toIso8601String())->toBe('2026-11-20T10:00:00+00:00')
        ->and($next?->endsAt->toIso8601String())->toBe('2026-11-20T14:00:00+00:00');
});

it('treats an Auckland event that ended half an hour ago as ended, though its digits read tomorrow', function (): void {
    // 00:30 on the 21st in Auckland (UTC+13) is 11:30 UTC on the 20th.
    $auckland = eventsTimelineEvent('published', '2026-11-20 20:00:00', '2026-11-21 00:30:00', 'Pacific/Auckland');

    expect(app(EventTimeline::class)->next($auckland->brand_id, eventsTimelineNow()))->toBeNull();
});

it('answers next for the asked brand only', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $this->withBrand($other);
    eventsTimelineEvent('running', '2026-11-19 10:00:00', '2026-11-22 18:00:00');
    $this->withBrand($brand);

    expect(app(EventTimeline::class)->next((string) $brand->getKey(), eventsTimelineNow()))->toBeNull()
        ->and(app(EventTimeline::class)->next((string) $other->getKey(), eventsTimelineNow()))->not->toBeNull();
});

it('names the latest earlier event that is neither draft nor cancelled as previous', function (): void {
    $current = eventsTimelineEvent('published', '2026-11-20 10:00:00', '2026-11-22 18:00:00');
    eventsTimelineEvent('concluded', '2025-11-20 10:00:00', '2025-11-22 18:00:00');
    $spring = eventsTimelineEvent('archived', '2026-05-01 10:00:00', '2026-05-03 18:00:00');
    eventsTimelineEvent('draft', '2026-08-01 10:00:00', '2026-08-02 18:00:00');
    eventsTimelineEvent('cancelled', '2026-09-01 10:00:00', '2026-09-02 18:00:00');
    eventsTimelineEvent('published', '2027-05-01 10:00:00', '2027-05-03 18:00:00');

    $other = Brand::factory()->create();
    $this->withBrand($other);
    eventsTimelineEvent('concluded', '2026-10-01 10:00:00', '2026-10-02 18:00:00');

    $previous = app(EventTimeline::class)->previous($current->brand_id, $current->id);

    expect($previous?->id)->toBe($spring->id)
        ->and($previous?->running)->toBeFalse();
});

it('prefers the predecessor the organiser linked', function (): void {
    $lastYear = eventsTimelineEvent('concluded', '2025-11-20 10:00:00', '2025-11-22 18:00:00');
    eventsTimelineEvent('archived', '2026-05-01 10:00:00', '2026-05-03 18:00:00');
    $current = eventsTimelineEvent('published', '2026-11-20 10:00:00', '2026-11-22 18:00:00', attributes: [
        'predecessor_event_id' => $lastYear->id,
    ]);

    expect(app(EventTimeline::class)->previous($current->brand_id, $current->id)?->id)->toBe($lastYear->id);
});

it('decides "started before" on instants', function (): void {
    // 10:00 in Berlin is 09:00 UTC; 20:00 in Auckland on the same date is
    // 07:00 UTC — earlier, although its digits read later.
    $current = eventsTimelineEvent('published', '2026-11-20 10:00:00', '2026-11-22 18:00:00', 'Europe/Berlin');
    $auckland = eventsTimelineEvent('concluded', '2026-11-20 20:00:00', '2026-11-20 23:00:00', 'Pacific/Auckland');

    expect(app(EventTimeline::class)->previous($current->brand_id, $current->id)?->id)->toBe($auckland->id);
});

it('answers no previous event for an unknown event or one of another brand', function (): void {
    $current = eventsTimelineEvent('published', '2026-11-20 10:00:00', '2026-11-22 18:00:00');
    eventsTimelineEvent('concluded', '2025-11-20 10:00:00', '2025-11-22 18:00:00');
    $other = Brand::factory()->create();

    expect(app(EventTimeline::class)->previous((string) $other->getKey(), $current->id))->toBeNull()
        ->and(app(EventTimeline::class)->previous($current->brand_id, (string) Str::ulid()))->toBeNull();
});

it('lists the non-cancelled events that ended in the half-open period, by end, on instants', function (): void {
    $from = CarbonImmutable::parse('2026-11-01 00:00:00', 'UTC');
    $to = CarbonImmutable::parse('2026-11-15 00:00:00', 'UTC');

    // Berlin 00:30 on the 1st is 23:30 UTC on 31 October: before the period.
    eventsTimelineEvent('concluded', '2026-10-31 18:00:00', '2026-11-01 00:30:00');
    // Berlin 01:00 on the 1st is exactly the period's first instant.
    $atStart = eventsTimelineEvent('concluded', '2026-10-31 18:00:00', '2026-11-01 01:00:00');
    $archived = eventsTimelineEvent('archived', '2026-11-02 10:00:00', '2026-11-03 12:00:00');
    $concluded = eventsTimelineEvent('concluded', '2026-11-04 10:00:00', '2026-11-05 18:00:00');
    eventsTimelineEvent('cancelled', '2026-11-05 10:00:00', '2026-11-06 18:00:00');
    // Los Angeles 17:00 on the 14th is 01:00 UTC on the 15th: after the period.
    eventsTimelineEvent('concluded', '2026-11-14 10:00:00', '2026-11-14 17:00:00', 'America/Los_Angeles');
    // Berlin 01:00 on the 15th is exactly `$to`, which the period excludes.
    eventsTimelineEvent('concluded', '2026-11-14 10:00:00', '2026-11-15 01:00:00');

    $other = Brand::factory()->create();
    $this->withBrand($other);
    eventsTimelineEvent('concluded', '2026-11-04 10:00:00', '2026-11-05 18:00:00');

    $timeline = app(EventTimeline::class);
    $ids = static fn (array $events): array => array_map(static fn (TimelineEvent $event): string => $event->id, $events);
    $expected = [$atStart->id, $archived->id, $concluded->id];

    expect($ids($timeline->endedBetween($atStart->brand_id, $from, $to)))->toBe($expected)
        // The same instants written in another zone are the same period.
        ->and($ids($timeline->endedBetween($atStart->brand_id, $from->setTimezone('Europe/Berlin'), $to->setTimezone('Europe/Berlin'))))->toBe($expected);
});

it('cuts long-ended published events in SQL but never a running event, however old its end', function (): void {
    eventsTimelineEvent('published', '2026-10-01 10:00:00', '2026-10-02 18:00:00'); // ended weeks ago
    $running = eventsTimelineEvent('running', '2026-10-01 10:00:00', '2026-10-02 18:00:00'); // overran its end
    $upcoming = eventsTimelineEvent('published', '2026-11-24 10:00:00', '2026-11-25 18:00:00');

    DB::enableQueryLog();
    $next = app(EventTimeline::class)->next($running->brand_id, eventsTimelineNow());
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($next?->id)->toBe($running->id);

    // The one events read carries the date cut for published rows …
    $read = collect($queries)->first(fn (array $q): bool => str_contains($q['query'], 'from "events"'));
    expect($read['query'])->toContain('"ends_at" >=');

    // … and without the running event the long-ended published one is not next either.
    Event::withoutBrandScope()->whereKey($running->id)->delete();

    expect(app(EventTimeline::class)->next($upcoming->brand_id, eventsTimelineNow())?->id)->toBe($upcoming->id);
});
