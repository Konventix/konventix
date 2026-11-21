<?php

declare(strict_types=1);

namespace Konventix\Event\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Konventix\Event\Database\Factories\EventFactory;
use Konventix\Event\Enums\AttendeeListVisibility;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * The concrete occurrence a brand puts on (SPEC.md "Owns" — Event): identity,
 * dates, lifecycle state, its days, and the venues it happens at
 * (many, with one primary — D-EVT-15). Almost everything else
 * hangs off this via a plain `event_id` ULID (ADR-0014) — Event imports no
 * other module's models (SPEC.md "Purpose").
 *
 * `starts_at`/`ends_at` are stored wall-clock, with `timezone` as the IANA
 * zone they are promised in (ADR-0027). They are *not* instants: read them
 * through `startsAtInstant()`/`endsAtInstant()` when you need a real,
 * comparable point in time. Never `Carbon::parse()` them inline elsewhere.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $name
 * @property string $slug
 * @property string|null $legacy_slug
 * @property string|null $description
 * @property string|null $banner_media_id
 * @property string|null $ticket_image_media_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string $timezone
 * @property EventLifecycleState $state
 * @property EventVisibility $visibility
 * @property ReentryPolicy $reentry_policy
 * @property AttendeeListVisibility $attendee_list_visibility
 * @property bool $seat_names_public
 * @property bool $seat_names_attendees
 * @property string|null $predecessor_event_id
 * @property Carbon|null $published_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $concluded_at
 * @property Carbon|null $archived_at
 * @property string|null $reason_code
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Event extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<EventFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'name',
        'slug',
        'legacy_slug',
        'description',
        'banner_media_id',
        'ticket_image_media_id',
        'starts_at',
        'ends_at',
        'timezone',
        'state',
        'visibility',
        'reentry_policy',
        'attendee_list_visibility',
        'seat_names_public',
        'seat_names_attendees',
        'predecessor_event_id',
        'published_at',
        'cancelled_at',
        'concluded_at',
        'archived_at',
        'reason_code',
    ];

    /**
     * The venues this event happens at (D-EVT-15: many, with one primary;
     * zero venues = online-only). Managed through `Actions\AssignVenue` /
     * `Actions\UnassignVenue`, never raw attach — assignment emits the
     * contract event consumers rely on.
     *
     * @return BelongsToMany<Venue, $this, EventVenue>
     */
    public function venues(): BelongsToMany
    {
        return $this->belongsToMany(Venue::class, 'event_venues')
            ->using(EventVenue::class)
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    public function primaryVenue(): ?Venue
    {
        return $this->venues->firstWhere(fn (Venue $venue): bool => (bool) $venue->pivot?->getAttribute('is_primary'));
    }

    /**
     * @return HasMany<EventDay, $this>
     */
    public function days(): HasMany
    {
        return $this->hasMany(EventDay::class)->orderBy('sequence');
    }

    /**
     * The venues of this event's own brand, the ones an operator may assign
     * (D-EVT-15). Read by `EditableEventQuery` for the edit page with
     * `BrandScope` removed; a plain brand-wide relation, not a pivot.
     *
     * @return HasMany<Venue, $this>
     */
    public function brandVenues(): HasMany
    {
        return $this->hasMany(Venue::class, 'brand_id', 'brand_id')->orderBy('name');
    }

    /**
     * The event's live hub layout, one row per event (design §6). Read by
     * `EditableEventQuery` for the hub editor with `BrandScope` removed.
     *
     * @return HasOne<EventHubLayout, $this>
     */
    public function hubLayout(): HasOne
    {
        return $this->hasOne(EventHubLayout::class);
    }

    /**
     * The event's LAN details and "not listed in LAN directories" switch
     * (D-PUB-01, #757), at most one row per event. Read by `EditableEventQuery`
     * for the console card with `BrandScope` removed, and by the LAN Party
     * Publishing document.
     *
     * @return HasOne<EventLanDetails, $this>
     */
    public function lanDetails(): HasOne
    {
        return $this->hasOne(EventLanDetails::class);
    }

    /**
     * The organizer's promised local start time, converted to a real instant
     * through this event's timezone (ADR-0027). The single accessor
     * consuming code must use instead of `Carbon::parse($event->starts_at)`.
     */
    public function startsAtInstant(): Carbon
    {
        return $this->wallClockToInstant('starts_at');
    }

    /**
     * The organizer's promised local end time, converted to a real instant
     * through this event's timezone (ADR-0027).
     */
    public function endsAtInstant(): Carbon
    {
        return $this->wallClockToInstant('ends_at');
    }

    /**
     * Whether the organizer's promised end has passed: the wall-clock end,
     * read in this event's zone (ADR-0027), is not after now. The same
     * boundary `Dashboard\EventsTimeline` uses (an event whose end is still
     * ahead has not ended), and what `ConcludeEvent` asks of a `Published` or
     * `Announced` event (D-EVT-17).
     */
    public function hasEnded(): bool
    {
        return $this->endsAtInstant()->lessThanOrEqualTo(now());
    }

    private function wallClockToInstant(string $attribute): Carbon
    {
        /** @var Carbon $wallClock */
        $wallClock = $this->getAttribute($attribute);

        return Carbon::parse($wallClock->format('Y-m-d H:i:s'), $this->timezone);
    }

    /**
     * Whether this event's landing route (routes/web/event.php) should
     * resolve rather than 404. `Unlisted` events are reachable via direct
     * link at any lifecycle state; `Public` events are reachable once they
     * have left `Draft` (SPEC.md "Event visibility").
     */
    public function isVisibleOnLanding(): bool
    {
        if ($this->visibility === EventVisibility::Unlisted) {
            return true;
        }

        return $this->state !== EventLifecycleState::Draft;
    }

    /**
     * `isVisibleOnLanding()` as a query, for the places that ask it about a
     * set of events rather than one — a venue is publicly reachable when
     * any event assigned to it is (`Venue::isPubliclyReachable()`). Keep the
     * two in step: the method is the rule, this is its SQL.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVisibleOnLanding(Builder $query): Builder
    {
        // Qualified: this scope is also called through
        // `Venue::events()`, whose query joins `event_venues`.
        return $query->where(function (Builder $inner): void {
            $inner->where($inner->qualifyColumn('visibility'), EventVisibility::Unlisted)
                ->orWhere($inner->qualifyColumn('state'), '!=', EventLifecycleState::Draft);
        });
    }

    /**
     * The events the public index (`event.index`) may enumerate. Stricter
     * than `isVisibleOnLanding()` on purpose, in both directions:
     *
     * - `Unlisted` means reachable by direct link and *not* listed. An
     *   unlisted event that appeared in the index would make the word mean
     *   nothing.
     * - `Archived` has been deliberately put away by the organizer, so it
     *   leaves the index while its landing page keeps resolving for anyone
     *   holding the link.
     *
     * `Cancelled` stays listed: a visitor who planned around an event needs
     * to be told it is off, and the landing page says so.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeListedPublicly(Builder $query): Builder
    {
        return $query->where('visibility', EventVisibility::Public)
            ->whereNotIn('state', [
                EventLifecycleState::Draft,
                EventLifecycleState::Archived,
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'state' => EventLifecycleState::class,
            'visibility' => EventVisibility::class,
            'reentry_policy' => ReentryPolicy::class,
            'attendee_list_visibility' => AttendeeListVisibility::class,
            'seat_names_public' => 'boolean',
            'seat_names_attendees' => 'boolean',
            'published_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'concluded_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    protected static function newFactory(): EventFactory
    {
        return EventFactory::new();
    }
}
