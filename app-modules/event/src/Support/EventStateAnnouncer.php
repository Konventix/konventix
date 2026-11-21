<?php

declare(strict_types=1);

namespace Konventix\Event\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventVenuesReplayed;
use Konventix\Event\Events\VenueAssigned;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventDay;

/**
 * Tells the rest of the application what is true about an event now:
 * `EventRescheduled`, `EventDaysChanged`, `EventDetailsUpdated`,
 * `EventSeatNamesPolicyChanged`, one `VenueAssigned` per venue (primary last)
 * and, with `$withState`, the lifecycle event for the current state. Shared by `event:replay-details` (rebuilding
 * read models) and the API's event import (which creates rows without the
 * transitions that would normally announce them). Deliberately never
 * `EventCreated`: several modules react to creation with side effects an
 * announcement must not repeat. See `ReplayEventDetailsCommand` for why the
 * order matters and why every listener has to be idempotent.
 */
final class EventStateAnnouncer
{
    /**
     * @param  list<array{day_id: string, date: string, sequence: int, label: string|null, day_ends_at: string|null}>|null  $days  pre-loaded day rows (see `dayRowsOf()`); null loads them
     * @return bool whether a lifecycle event was emitted (a draft has none)
     */
    public static function announce(Event $event, bool $withState, ?array $days = null): bool
    {
        $days ??= self::dayRowsOf(new Collection([$event]))[$event->id] ?? [];

        event(new EventRescheduled(
            eventId: $event->id,
            startsAt: $event->starts_at->format('Y-m-d H:i:s'),
            endsAt: $event->ends_at->format('Y-m-d H:i:s'),
            timezone: $event->timezone,
            brandId: $event->brand_id,
        ));

        event(new EventDaysChanged(
            eventId: $event->id,
            brandId: $event->brand_id,
            days: $days,
        ));

        event(new EventDetailsUpdated(
            eventId: $event->id,
            brandId: $event->brand_id,
            slug: $event->slug,
            name: $event->name,
            visibility: $event->visibility->value,
            bannerMediaId: $event->banner_media_id,
            ticketImageMediaId: $event->ticket_image_media_id,
        ));

        // The seat-plan names switch (ADR-0089 §2): Resources' window only
        // *names* a row that exists, which the schedule above has just made.
        event(new EventSeatNamesPolicyChanged(
            eventId: $event->id,
            brandId: $event->brand_id,
            // Cast: a row just created from a partial attribute list (the
            // import) has not read its column default back.
            seatNamesPublic: (bool) $event->seat_names_public,
            seatNamesAttendees: (bool) $event->seat_names_attendees,
        ));

        // Every venue, the primary last: Resources' `resource_event_venues`
        // offers all of an event's venues (#378). Consumers that only care
        // about the primary ignore `isPrimary: false`.
        $primary = $event->primaryVenue();

        foreach ($event->venues->sortBy(fn ($venue): int => $venue->id === $primary?->id ? 1 : 0) as $venue) {
            event(new VenueAssigned(
                eventId: $event->id,
                venueId: $venue->id,
                brandId: $event->brand_id,
                name: $venue->name,
                city: $venue->city,
                isPrimary: $venue->id === $primary?->id,
            ));
        }

        // The full venue set, so a read model can prune rows of venues the
        // event no longer has (#452).
        event(new EventVenuesReplayed(
            eventId: $event->id,
            brandId: $event->brand_id,
            venueIds: array_values($event->venues->pluck('id')->map(strval(...))->all()),
        ));

        if ($withState) {
            $lifecycle = self::lifecycleEventFor($event);

            if ($lifecycle !== null) {
                event($lifecycle);

                return true;
            }
        }

        return false;
    }

    /**
     * The day rows of a whole chunk, in `EventDaysChanged`'s payload shape
     * and `sequence` order, keyed by event id. One query per chunk rather
     * than one per event, and rebuilt from the same five fields
     * `Actions\SyncEventDays` emits, so a replayed payload is
     * indistinguishable from the one the editor fires.
     *
     * `withoutBrandScope()` constrained by event id, exactly as
     * `SyncEventDays::daysOf()` does and for the same reason: `EventDay` is
     * brand-owned, so a scoped read from a console request that happens to
     * carry an operator context (ADR-0029) would come back empty and this
     * command would quietly tell every consumer that every event lost its
     * days (.ai/rules/app-modules-src.md).
     *
     * @param  Collection<int, Event>  $events
     * @return array<string, list<array{day_id: string, date: string, sequence: int, label: string|null, day_ends_at: string|null}>>
     */
    public static function dayRowsOf(Collection $events): array
    {
        return EventDay::withoutBrandScope()
            ->whereIn('event_id', $events->modelKeys())
            ->orderBy('sequence')
            ->get()
            ->groupBy('event_id')
            ->map(fn (Collection $days): array => array_values($days
                ->map(fn (EventDay $day): array => [
                    'day_id' => $day->id,
                    'date' => $day->date->toDateString(),
                    'sequence' => $day->sequence,
                    'label' => $day->label,
                    'day_ends_at' => $day->day_ends_at,
                ])->all()))
            ->all();
    }

    /**
     * The one lifecycle event that says what state this event is in *now*,
     * or null for a draft, which has no lifecycle event at all — a
     * projection that never heard one is already indistinguishable from one
     * that heard "draft", and a draft's public surfaces are closed either
     * way.
     *
     * Only the current state, never the path that led to it: replaying
     * `EventConcluded` before `EventArchived` for an archived event would
     * restart Compliance's retention clock from today, and nothing that
     * holds the state needs the history to arrive at the right answer.
     * That is also why `EventUnpublished` never appears here — unpublishing
     * lands on `Announced`, and `EventAnnounced` is what says so.
     *
     * Two of the seven states keep no timestamp of their own (`Announced`
     * and `Running` have no column — `AnnounceEvent` and `StartEvent` pass
     * `now()`), so those fall back to the row's own `updated_at`. That is
     * approximate on purpose and costs nothing: the only consumers of those
     * two payloads' timestamps ignore them or take the first value they
     * ever saw (`Registration\Listeners\ProjectEventSummary::markPublic()`
     * writes only `whereNull('public_since')`). The four that *are* stored
     * — published, cancelled, concluded, archived — are replayed exactly,
     * so Compliance's clock and Admission's access-ended stamps land on the
     * same instants they did the first time. Every one of them arrives as a
     * `CarbonImmutable` rather than an `Illuminate\Support\Carbon`, which is
     * why the helper below takes `CarbonInterface`; see the comment there.
     */
    private static function lifecycleEventFor(Event $event): EventAnnounced|EventPublished|EventStarted|EventConcluded|EventCancelled|EventArchived|null
    {
        // `?CarbonInterface`, never `Illuminate\Support\Carbon`: this
        // application calls `Date::use(CarbonImmutable::class)`
        // (`AppServiceProvider`), so every `datetime` cast, both timestamp
        // columns and `now()` itself hand over a `CarbonImmutable` — a
        // *sibling* of `Illuminate\Support\Carbon`, not a subclass. The
        // interface is the only type that accepts both, and the `null`
        // arguments below (the two states that store no timestamp) were the
        // only reason the narrower hint ever survived a call.
        //
        // PHPStan cannot see this: `Event`'s own `@property` lines declare
        // `Carbon|null`, so the mismatch was a runtime TypeError rather than
        // an analysis error.
        $at = static fn (?CarbonInterface $stored): string => ($stored ?? $event->updated_at ?? $event->created_at ?? now())->toIso8601String();

        return match ($event->state) {
            EventLifecycleState::Draft => null,
            EventLifecycleState::Announced => new EventAnnounced($event->id, $event->brand_id, $at(null)),
            EventLifecycleState::Published => new EventPublished($event->id, $event->brand_id, $at($event->published_at)),
            EventLifecycleState::Running => new EventStarted($event->id, $event->brand_id, $at(null)),
            EventLifecycleState::Concluded => new EventConcluded($event->id, $event->brand_id, $at($event->concluded_at)),
            EventLifecycleState::Cancelled => new EventCancelled($event->id, $event->brand_id, $event->reason_code ?? '', $at($event->cancelled_at)),
            EventLifecycleState::Archived => new EventArchived($event->id, $event->brand_id, $at($event->archived_at)),
        };
    }
}
