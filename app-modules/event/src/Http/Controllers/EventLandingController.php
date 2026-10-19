<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventDay;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\PublicEventsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Calendar\CalendarFile;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * Event's public surface: the brand's event list and one event's landing page
 * (SPEC.md "Event visibility" — "the public landing route resolved on the
 * brand's own domain"), rendered as Inertia pages from the module's own pages
 * directory — the Slice 1 resolution made `.ai/rules/resources.md`'s
 * convention real.
 *
 * Wall-clock schedule prints as promised (ADR-0027): the props carry the
 * organizer's local times plus the zone, never `new Date()`-parsed instants.
 */
final class EventLandingController
{
    public function __construct(
        private readonly SlotRegistry $slots,
        private readonly BrandUrl $brandUrl,
    ) {}

    /**
     * The brand's public event list — what the topbar's "Events" entry points
     * at, and the only enumeration of events a visitor gets.
     *
     * Upcoming and past are split here rather than in the page because the
     * split needs real instants: `starts_at`/`ends_at` are wall-clock values
     * whose meaning depends on each event's own zone (ADR-0027), so two
     * events an hour apart on the wall can be a day apart in fact. The
     * database can only order the wall-clock strings, which is why the
     * partition happens in PHP, over `endsAtInstant()`.
     */
    public function index(Request $request, ActionDispatcher $dispatcher): Response
    {
        $now = Carbon::now();

        [$past, $upcoming] = $this->reader($request, $dispatcher)
            ->query(PublicEventsQuery::class)
            ->get()
            ->partition(fn (Event $event): bool => $event->endsAtInstant()->lessThan($now));

        return Inertia::render('event/Index', [
            'upcoming' => $upcoming->values()->map($this->summarize(...))->all(),
            // Most recent first: a visitor looking back wants last year, not
            // the first edition ever.
            'past' => $past->sortByDesc(fn (Event $event): Carbon => $event->startsAtInstant())
                ->values()
                ->map($this->summarize(...))
                ->all(),
        ]);
    }

    /**
     * @return array{slug: string, name: string, description: string|null, state: string, startsAt: string, endsAt: string, timezone: string, venue: string|null}
     */
    private function summarize(Event $event): array
    {
        $primary = $event->primaryVenue() ?? $event->venues->first();

        return [
            'slug' => $event->slug,
            'name' => $event->name,
            'description' => $event->description,
            'state' => $event->state->value,
            'startsAt' => $event->starts_at->format('Y-m-d H:i'),
            'endsAt' => $event->ends_at->format('Y-m-d H:i'),
            'timezone' => $event->timezone,
            'venue' => $primary?->city,
        ];
    }

    /**
     * `GET /events/{slug}` for a slug no event of this brand carries (#309):
     * when an event holds it as its `legacy_slug`, answer 301 onto that
     * event's canonical URL so old links and search engines move over;
     * otherwise the same 404 the binding would have given. A hidden event
     * 404s here too, so the redirect never reveals a slug `show()` would
     * not render. Brand scoping is the ambient `BrandScope`, as for the
     * binding itself; the query string rides along.
     *
     * The segment is lowercased for this lookup only: legacy slugs are
     * stored lowercase (`EventData::prepareForPipeline()`), and an older
     * system's links may carry capitals. The canonical binding stays exact.
     */
    public function redirectLegacySlug(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $event = $this->reader($request, $dispatcher)
            ->query(PublicEventsQuery::class, true)
            ->without('venues')
            ->where('legacy_slug', Str::lower((string) $request->route('event')))
            ->first();

        // `PublicEventsQuery` with `true` is `visibleOnLanding()`, the SQL of the landing rule.
        abort_if($event === null, 404);

        $query = $request->getQueryString();
        $target = route('event.show', ['event' => $event->slug]).($query === null ? '' : '?'.$query);

        return redirect()->to($target, 301);
    }

    /**
     * A visitor reads as the named `event:public` actor, a signed-in person as
     * themselves (spec D2, precedent `agenda` `ProgrammeController`).
     */
    private function reader(Request $request, ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $request->user() === null ? $dispatcher->as(Actor::system('event:public')) : $dispatcher;
    }

    public function show(Event $event, MediaLibrary $media, BrandCache $cache): Response
    {
        abort_unless($event->isVisibleOnLanding(), 404);

        // Visibility stays live above. The brand- and event-wide payload
        // (nothing here depends on the viewer) is cached in the event's
        // scope for a minute and moved by Event, EventDay, Venue and
        // event_venues writes; the slots below stay live.
        $public = $cache->rememberIn(
            $event->brand_id,
            'event:'.$event->getKey(),
            'landing',
            fn (): array => $this->publicParts($event, $media),
            60,
        );

        return Inertia::render('event/Landing', [
            ...$public,
            // What a visitor can actually *do* here. Event owns none of it
            // and knows none of it: Registration contributes the offers
            // through the `event.landing` slot, and the slot applies the
            // per-brand activation gate (ADR-0003 point 3) on the way out.
            // Registration is Core and so always active, but the gate is what
            // lets a gateable module — Competition's schedule, Staffing's
            // call for volunteers — join this page later without Event
            // learning it exists.
            'slots' => $this->slotEntries('event.landing', $event),
            // What belongs below the event details (days and venues), e.g.
            // the sponsors: a second region, so a module can choose its side
            // of them without Event knowing the module.
            'slotsAfter' => $this->slotEntries('event.landing.after', $event),
        ]);
    }

    /**
     * @return array{event: array<string, mixed>, days: list<array<string, mixed>>, venues: list<array<string, mixed>>}
     */
    private function publicParts(Event $event, MediaLibrary $media): array
    {
        // The banner (#292): resolved through the library, which answers null
        // for a picture that has since been deleted — the page then simply
        // has no hero rather than a broken image.
        $banner = $event->banner_media_id === null ? null : $media->referenceFor($event->banner_media_id, absolute: false);

        $pictures = $media->referencesFor(array_values($event->venues
            ->pluck('primary_media_id')
            ->filter()
            ->map(strval(...))
            ->all()), absolute: false);

        return [
            'event' => [
                'name' => $event->name,
                'description' => $event->description,
                'bannerUrl' => $banner['url'] ?? null,
                'bannerAlt' => $banner['altText'] ?? null,
                'state' => $event->state->value,
                'startsAt' => $event->starts_at->format('Y-m-d H:i'),
                'endsAt' => $event->ends_at->format('Y-m-d H:i'),
                'timezone' => $event->timezone,
            ],
            'days' => array_values($event->days->map(fn (EventDay $day): array => [
                'date' => $day->date->toDateString(),
                'sequence' => $day->sequence,
                'label' => $day->label,
            ])->all()),
            // Each venue links to its own public page and wears its primary
            // picture (Task 18). The link always resolves from here: a venue
            // is publicly reachable exactly while an event of this kind is,
            // and this one is, or the page would have 404'd above.
            'venues' => array_values($event->venues->map(function (Venue $venue) use ($pictures): array {
                $picture = $venue->primary_media_id === null
                    ? null
                    : ($pictures[$venue->primary_media_id] ?? null);

                return [
                    'slug' => $venue->slug,
                    'name' => $venue->name,
                    'addressLine1' => $venue->address_line1,
                    'postalCode' => $venue->postal_code,
                    'city' => $venue->city,
                    'isPrimary' => (bool) $venue->pivot?->getAttribute('is_primary'),
                    'imageUrl' => $picture['url'] ?? null,
                    'imageAlt' => $picture['altText'] ?? null,
                ];
            })->all()),
        ];
    }

    /**
     * @return list<array{module: string, component: string, props: array<string, mixed>}>
     */
    private function slotEntries(string $slot, Event $event): array
    {
        return array_values($this->slots->for($slot, ['eventId' => $event->getKey(), 'eventSlug' => $event->slug])
            ->map(fn (array $entry): array => [
                'module' => $entry['module'],
                'component' => $entry['component'],
                'props' => $entry['props'],
            ])
            ->all());
    }

    /**
     * Spec §6.2: public, no authentication — the only gate is the same
     * visibility rule `show()` enforces, so a draft event's calendar file
     * is as unreachable as its landing page.
     *
     * `LOCATION` carries the primary venue's name and full address (§6.1's
     * original wording): unlike Task 32's mail attachment, this route
     * reads Event's own `Venue` rows directly rather than a read-model
     * projection off `VenueAssigned`, so it is not limited to name-and-city
     * (§13's 2026-09-11 venue amendment covers the projection, not this).
     */
    public function calendar(Event $event): HttpResponse
    {
        abort_unless($event->isVisibleOnLanding(), 404);

        $venue = $event->primaryVenue() ?? $event->venues->first();

        $ics = CalendarFile::forEvent(
            uid: $event->getKey().'@'.$this->hostFor($event->brand),
            summary: $event->name,
            description: $event->description,
            location: $venue === null
                ? null
                : sprintf('%s, %s, %s %s', $venue->name, $venue->address_line1, $venue->postal_code, $venue->city),
            url: route('event.show', ['event' => $event->slug]),
            startsAt: $event->startsAtInstant(),
            endsAt: $event->endsAtInstant(),
            lastModifiedAt: $event->updated_at,
        );

        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$event->slug.'.ics"',
        ]);
    }

    /**
     * `CalendarFile::forEvent()`'s `UID` is the event id plus the brand's
     * host (spec §6.1), so re-importing updates one entry rather than
     * duplicating it. Reads the brand's *primary* domain through
     * `BrandUrl` — the same service every other cross-module link in this
     * codebase uses to reach a brand's host from outside a request —
     * rather than `request()->getHost()`, so the identifier is the same
     * across a brand's several domains (apex, www) and across two visits
     * on different ones. Falls back to `APP_URL`'s host on a brand with no
     * domain configured yet, mirroring `RegistrationMailer::brandAbsolute()`'s
     * own fallback.
     */
    private function hostFor(Brand $brand): string
    {
        $origin = $this->brandUrl->baseFor($brand);

        return $origin === null
            ? (string) parse_url((string) config('app.url'), PHP_URL_HOST)
            : (string) parse_url($origin, PHP_URL_HOST);
    }
}
