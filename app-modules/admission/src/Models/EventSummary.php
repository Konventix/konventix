<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * An event as Admission knows it (ADR-0004: this module may not read
 * Event's models, so it projects what it needs from Event's contract
 * events) — design doc §13, 2026-09-11 amendment "Admission learns event
 * facts".
 *
 * Exists for the ticket's event band (§4.2) and, through
 * `Konventix\Platform\Calendar\CalendarFile`, the calendar file's
 * `LOCATION`: a name, a local start and end plus the timezone they are
 * promised in (ADR-0027 — stored wall-clock, exactly as Event's own
 * `starts_at`/`ends_at`), and the primary venue's name and city.
 *
 * Sits beside `EntranceEventProfile`, which holds only the day calendar and
 * the re-entry policy the door needs offline (ADR-0033) — a different
 * concern, not extended for this.
 *
 * `closed_at` is the instant the event first closed (`EventConcluded`,
 * `EventArchived` or `EventCancelled`, whichever came first): the one fact
 * `Support\EventClosing` reads to refuse self-service holder changes.
 *
 * No factory: rows exist only through `Listeners\ProjectEventSummary`, so a
 * test emits `EventCreated`/`EventRescheduled`/`VenueAssigned` rather than
 * inventing an event.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $name
 * @property string|null $slug
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property string|null $timezone
 * @property string|null $venue_label
 * @property string|null $venue_id
 * @property string|null $banner_media_id
 * @property string|null $ticket_image_media_id
 * @property Carbon|null $closed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EventSummary extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'admission_event_summaries';

    protected $fillable = ['event_id', 'name', 'slug', 'starts_at', 'ends_at', 'timezone', 'venue_label', 'venue_id', 'banner_media_id', 'ticket_image_media_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * Whether Admission has heard the event close (D-ADM-10, ADR-0092): it
     * was concluded, archived or cancelled. The lifecycle state decides,
     * never the end date.
     */
    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * The picture a ticket shows for this event: the dedicated ticket image,
     * else the banner. The one place the fallback lives — the ticket page,
     * the PDF and the claim-link mail all ask here.
     */
    public function ticketImageOrBannerMediaId(): ?string
    {
        return $this->ticket_image_media_id ?? $this->banner_media_id;
    }

    /**
     * The event's start as the instant its wall clock is in `timezone`
     * (ADR-0027), carrying that zone's offset — what the ticket page sends
     * the browser, which words it on the event's clock (ADR-0088). Null until
     * `EventCreated` was heard.
     */
    public function startsAtInstant(): ?CarbonImmutable
    {
        return $this->wallClockInstant($this->starts_at);
    }

    /** The event's end as an instant, by the same rule as `startsAtInstant()`. */
    public function endsAtInstant(): ?CarbonImmutable
    {
        return $this->wallClockInstant($this->ends_at);
    }

    private function wallClockInstant(?CarbonInterface $wallClock): ?CarbonImmutable
    {
        if ($wallClock === null || $this->timezone === null) {
            return null;
        }

        return CarbonImmutable::parse($wallClock->format('Y-m-d H:i:s'), $this->timezone);
    }
}
