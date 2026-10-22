<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * An event as Competition knows it (design §10, ADR-0004): the two facts the
 * public tournament pages need and Competition may not read from Event's
 * models — the `slug` `/events/{slug}/tournaments` resolves by, and the
 * `name` the pages are headed with.
 *
 * And the event's lifecycle `state`, because a draft event is nobody's
 * business: Event's own landing page 404s it, and so do these pages
 * (`isPublic()`).
 *
 * No factory: rows exist only through `Listeners\ProjectEventSummary`, so a
 * test emits `EventCreated` rather than inventing one. An event that
 * predates the projection arrives through `event:replay-details
 * --with-state`, which re-emits `EventDetailsUpdated` and the event's
 * current lifecycle event for every event.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $slug
 * @property string|null $name
 * @property string|null $state
 * @property string|null $visibility `EventVisibility`'s value (`public`, `unlisted`); null until the event's details were heard (D-CMP-46)
 * @property string|null $timezone the event's IANA zone (ADR-0027), for showing match times on its wall clock
 * @property string|null $starts_at the event's start, `Y-m-d H:i:s` on its wall clock (ADR-0027)
 * @property string|null $ends_at the event's end, `Y-m-d H:i:s` on its wall clock (ADR-0027)
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EventSummary extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'competition_event_summaries';

    protected $fillable = ['event_id', 'slug', 'name', 'state', 'visibility', 'timezone', 'starts_at', 'ends_at'];

    /**
     * The lifecycle states in which an event's tournaments are public —
     * Agenda's set for the public programme (`Agenda\Models\EventSummary`),
     * spelled as `EventLifecycleState`'s backing values because Competition
     * may import only Event's events (ADR-0004).
     *
     * `draft` and `announced` are the organizer's workbench, `cancelled` and
     * `archived` are over and the event's own landing page says so;
     * `concluded` stays up, because a bracket is also a record of what
     * happened.
     */
    private const PUBLIC_STATES = ['published', 'running', 'concluded'];

    /** `EventVisibility::Public`'s value, spelled here because only Event's events may be imported (ADR-0004). */
    public const string VISIBILITY_PUBLIC = 'public';

    /**
     * Whether `/events/{slug}/tournaments` and the pages under it resolve.
     * A null state is "nobody has told us yet", and the answer is no — the
     * same safe default Agenda takes; the backfill closes it.
     */
    public function isPublic(): bool
    {
        return in_array($this->state, self::PUBLIC_STATES, true);
    }

    /**
     * {@see self::scopeListedPublicly()} for a row in hand: the tournaments
     * are public and the event is a `public` one. Read by the block editors
     * to say a page would show nothing for an event that is not listed.
     */
    public function isListedPublicly(): bool
    {
        return $this->name !== null && $this->isPublic() && $this->visibility === self::VISIBILITY_PUBLIC;
    }

    /**
     * The same question for a participant write, which is keyed by a
     * competition's or an entrant's id and never passes through
     * `/events/{slug}`: a competition of a draft event must not take an
     * entry, a report or an interest by id either (final review, part 4,
     * M10; fix wave B, item 3). The page's rule exactly — a projected name
     * and a public state — through the ambient `BrandScope`, so another
     * brand's event is as absent as a draft.
     */
    public static function isPublicEvent(string $eventId): bool
    {
        /** @var self|null $event */
        $event = self::query()->where('event_id', $eventId)->first();

        return $event !== null && $event->name !== null && $event->isPublic();
    }

    /**
     * `isPublicEvent()` in SQL, for a Query that must narrow many rows at
     * once (ADR-0015 step 4, R27): a projected name and a public lifecycle
     * state.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->whereNotNull('name')->whereIn('state', self::PUBLIC_STATES);
    }

    /**
     * The events a page that is addressed by no event may *name* (D-CMP-46,
     * the page-builder blocks): the public tournament pages' rule
     * ({@see self::scopePubliclyVisible()}) and, on top of it, a `public`
     * rather than an `unlisted` event — `Unlisted` is reachable by direct
     * link and never listed, the promise `tickets-for-event` keeps with
     * Registration's `EventSummary::scopeListedPublicly()`. A row that was
     * never told its visibility reads as not listable, the safe direction.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeListedPublicly(Builder $query): Builder
    {
        return $this->scopePubliclyVisible($query)->where('visibility', self::VISIBILITY_PUBLIC);
    }

    /** The event's start as an instant, or null until `EventCreated`/`EventRescheduled` was heard. */
    public function startsAtInstant(): ?CarbonImmutable
    {
        return $this->wallClockInstant($this->starts_at);
    }

    /** The event's end as an instant — the board's default deadline (design §4.3). */
    public function endsAtInstant(): ?CarbonImmutable
    {
        return $this->wallClockInstant($this->ends_at);
    }

    private function wallClockInstant(?string $wallClock): ?CarbonImmutable
    {
        if ($wallClock === null || $wallClock === '') {
            return null;
        }

        return CarbonImmutable::parse($wallClock, $this->timezone ?? 'UTC')->utc();
    }
}
