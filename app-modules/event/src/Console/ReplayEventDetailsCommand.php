<?php

declare(strict_types=1);

namespace Konventix\Event\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Event\Models\Event;
use Konventix\Event\Support\EventStateAnnouncer;

/**
 * Re-emits `EventRescheduled`, `EventDetailsUpdated`, `EventDaysChanged`
 * and `VenueAssigned` for each of its venues — for every event
 * (or one), carrying the row's current values. Read models in other modules
 * project from these events and therefore only know events that changed
 * after the projection existed; Resources' `resource_event_windows` was the
 * first that needed a backfill when a brand switches the module on
 * mid-season, and Admission's `admission_event_summaries` (design doc §13)
 * is the first that needs the venue too. A replay rebuilds them from the
 * contract, which is what ADR-0004 promises — the same shape as
 * `identity:replay-profiles`.
 *
 * Order matters and is deliberate: the schedule first, because it is the
 * event that can *create* a projection's row (it carries the times and,
 * since S0, the brand); the day set second, because it belongs to the
 * schedule and every consumer of it replaces its own copy wholesale; the
 * details third, because they only *name* a row that already exists; the
 * venue last, because without a row already standing there is nothing to
 * attach a `LOCATION` to. Idempotent by construction: every consumer
 * upserts.
 *
 * `EventDaysChanged` is not gated on a flag, for the same reason the three
 * around it are not: it carries the *complete current* day set rather than
 * a transition, so re-emitting it tells a consumer what is true now and
 * nothing about how it got there. Its only two listeners replace their own
 * copy outright — Agenda's `ProjectEventSummary::handleDaysChanged()` and
 * Admission's `ProjectEventDaysOnEventDaysChanged` → `ProjectEntranceEventProfile::days()`
 * — and it implements no `AuditableEvent`, so Compliance's wildcard
 * subscriber ignores it. Both read models had the same silent gap: without
 * this, Agenda's `agenda_event_summaries.days` stays `NULL` and a
 * backfilled event's public programme renders empty however many items are
 * published, and Admission's `entrance_event_profiles.days` stays `NULL`
 * and a door has no day calendar to resolve a scan against. An event with
 * no day rows emits the empty set, which is its true current value.
 *
 * `VenueAssigned` is re-fired for every venue of the event, the primary
 * last (#378: Resources' `resource_event_venues` offers all of them in the
 * plan dialog). Consumers that only care about the primary — a ticket's
 * event band, a calendar `LOCATION` (design §4.2, §6.1) — ignore
 * `isPrimary: false`, exactly as they do on a live `AssignVenue`. An event
 * with no venue emits none; a
 * backfilled summary for it therefore has no venue, which every consumer
 * must already tolerate (design §11).
 *
 * `--with-state` adds one more: the single lifecycle event that says what
 * state the event is in *now* (`lifecycleEventFor()`). Agenda's
 * `agenda_event_summaries` is the first read model whose whole public
 * surface hangs off that state — an event backfilled without it keeps a
 * `null` state and its programme has no public page at all until the next
 * transition, which for a published event may be never. Off by default,
 * because the four events above name and schedule a row while a lifecycle
 * event is a transition, and re-announcing one is only safe as long as
 * every listener on the seven is idempotent. That was verified module by
 * module when the option was added (see `docs/operations.md`); anyone
 * registering a *new* listener on one of them owes the same check.
 *
 * Deliberately not `EventCreated`: several modules react to creation with
 * side effects a replay must not repeat.
 */
final class ReplayEventDetailsCommand extends Command
{
    protected $signature = 'event:replay-details
        {--event= : Replay one event by ULID instead of every event}
        {--with-state : Also re-emit the current lifecycle event of each event, for read models that hold the lifecycle state}
        {--chunk=200 : Events per database round trip}';

    protected $description = 'Re-emit EventRescheduled, EventDaysChanged, EventDetailsUpdated and the primary VenueAssigned for existing events so downstream read models can be rebuilt';

    public function handle(): int
    {
        $only = $this->option('event');
        $only = is_string($only) && $only !== '' ? $only : null;
        $withState = (bool) $this->option('with-state');
        $chunk = max(1, (int) $this->option('chunk'));

        $query = Event::withoutBrandScope()->with('venues');

        if ($only !== null) {
            $query->whereKey($only);
        }

        $replayed = 0;
        $states = 0;

        $query->chunkById($chunk, function (Collection $events) use (&$replayed, &$states, $withState): void {
            $daysByEvent = EventStateAnnouncer::dayRowsOf($events);

            /** @var Event $event */
            foreach ($events as $event) {
                if (EventStateAnnouncer::announce($event, $withState, $daysByEvent[$event->id] ?? [])) {
                    $states++;
                }

                $replayed++;
            }
        });

        if ($only !== null && $replayed === 0) {
            $this->components->error("No event [{$only}].");

            return self::FAILURE;
        }

        $this->components->info("Replayed {$replayed} event(s).");

        if ($withState) {
            $this->components->info("Re-emitted the lifecycle state of {$states} event(s); a draft has none to re-emit.");
        }

        return self::SUCCESS;
    }
}
