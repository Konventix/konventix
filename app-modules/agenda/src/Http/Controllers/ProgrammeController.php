<?php

declare(strict_types=1);

namespace Konventix\Agenda\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Agenda\Data\ProgrammeDayData;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Programme\ProgrammeBuilder;
use Konventix\Agenda\Queries\ProgrammeEventsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Caching\BrandCache;

/**
 * The public programme (design §6): one grid per event day, a day
 * switcher, a track filter.
 *
 * A programme is an announcement — gating it behind an account would defeat
 * the point of publishing one (design §6). It is still read through a Query
 * (spec D2): a visitor reads as the named `agenda:public` actor, a signed-in
 * person as themselves; the module's per-brand activation is applied to the
 * route file by `ModuleServiceProvider` (ADR-0003).
 *
 * The route hands over a **slug, not a bound model**: `{event:slug}` would
 * need Event's Eloquent model, which this module may not import
 * (ADR-0004). The slug is resolved against Agenda's own read model
 * instead, whose row `Listeners\ProjectEventSummary` keeps current. An
 * event this module has never been told about has no programme to show and
 * 404s, which is the same answer it would give for a slug that names
 * nothing.
 *
 * `BrandScope` is deliberately left on: this runs on the brand's own host,
 * so the scope is exactly the right filter and two brands may hold the
 * same slug (ADR-0010).
 */
final class ProgrammeController
{
    public function __invoke(Request $request, string $slug, ProgrammeBuilder $builder, ActionDispatcher $dispatcher): Response
    {
        $reader = $request->user() === null ? $dispatcher->as(Actor::system('agenda:public')) : $dispatcher;

        // A programme is only an announcement once the event itself is one:
        // `ProgrammeEventsQuery` carries that rule (a system actor passes the
        // capability check, so the builder is the only gate). A draft event's
        // schedule is a workbench, reachable by guessing a slug it would
        // publish next year's half-finished plan by accident. The *editor*
        // stays open for exactly that event — that is where a programme gets
        // built.
        /** @var EventSummary|null $summary */
        $summary = $reader->query(ProgrammeEventsQuery::class)->where('slug', $slug)->first();

        abort_if($summary === null, 404);

        $timezone = $summary->eventTimezone();

        return Inertia::render('agenda/Programme', [
            'event' => [
                'name' => $summary->name,
                'slug' => $slug,
                // ADR-0027: the zone the page's wall clocks are promised in,
                // printed beside them so a visitor from elsewhere can tell.
                'timezone' => $timezone,
                // Which day the switcher opens on. "Today" means today in
                // the *event's* zone, and the browser may not reach for a
                // zone database of its own (`.ai/rules/js.md`) — so the one
                // side that knows the zone answers it.
                'today' => CarbonImmutable::now($timezone)->toDateString(),
            ],
            // Days with no items at all are not in here — `ProgrammeBuilder`
            // omits them rather than offering the switcher an empty grid.
            // Cached per event and locale (0.24.2), bumped by `Programme\InvalidateProgramme`;
            // the 60 s TTL also covers the competition blocks' live-ish start.
            'days' => app(BrandCache::class)->rememberIn(
                $summary->brand_id,
                'programme:'.$summary->event_id,
                'days:'.app()->getLocale().':'.$slug,
                static fn (): array => json_decode((string) json_encode(array_map(
                    static fn (ProgrammeDayData $day): array => $day->toArray(),
                    $builder->forEvent(
                        eventId: $summary->event_id,
                        brandId: $summary->brand_id,
                        days: $summary->programmeDays(),
                        timezone: $timezone,
                        // A selected competition's block links to its page under
                        // this event's slug (§4.5).
                        eventSlug: $slug,
                    ),
                ), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
                60,
            ),
        ]);
    }
}
