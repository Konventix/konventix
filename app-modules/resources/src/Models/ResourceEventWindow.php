<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * When an event runs, as Resources knows it (ADR-0004: this module may not
 * read Event's models, so it projects what it needs from Event's contract
 * events).
 *
 * Exists only to give whole-event resource claims an interval, which
 * ADR-0020 requires every booking to carry — and, since D-RES-07, to say
 * whether the event may be *named* on a public page: `public_since`,
 * `visibility` and `archived_at` are the projection of
 * `Event::scopeListedPublicly()`, kept by `Listeners\ProjectEventWindow`
 * from Event's contract events (the public seat-plan block owes the listing
 * rule `/shop` owes, because a brand page is addressed by no event).
 *
 * `concluded_at`, `archived_at` and `cancelled_at` together say whether the
 * event is closed ({@see self::isClosed()}): from then on a buyer or holder
 * changes no seat (D-RES-15, ADR-0092).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $name
 * @property string|null $slug
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property Carbon|null $public_since
 * @property string|null $visibility
 * @property Carbon|null $archived_at
 * @property bool $seat_names_public
 * @property bool $seat_names_attendees #817: signed-in attendees see every occupied place's handle
 * @property string|null $timezone the IANA zone of the event's wall clock (ADR-0027, #614)
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $concluded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ResourceEventWindow extends Model
{
    use BelongsToBrand;
    use HasUlids;

    /**
     * The one visibility a listing surface may show, compared as a string:
     * `Konventix\Event\Enums\EventVisibility` is Event's and this module may
     * not import it (ADR-0004).
     */
    public const string VISIBILITY_PUBLIC = 'public';

    protected $fillable = ['event_id', 'name', 'slug', 'starts_at', 'ends_at'];

    /**
     * This module's projection of `Event::scopeListedPublicly()`: out of
     * `Draft` (`public_since`), `Public` rather than `Unlisted`
     * (`visibility`) and not archived. A window that has never been told its
     * visibility is null and reads as not listed — the safe direction.
     *
     * @param  Builder<ResourceEventWindow>  $query
     * @return Builder<ResourceEventWindow>
     */
    public function scopeListedPublicly(Builder $query): Builder
    {
        return $query
            ->whereNotNull('public_since')
            ->where('visibility', self::VISIBILITY_PUBLIC)
            ->whereNull('archived_at');
    }

    /**
     * Whether the event has begun: `starts_at` is the projected instant
     * (ADR-0027), so this is a plain comparison. The registrant's group name
     * closes with it (ADR-0090, D-RES-14).
     */
    public function hasStarted(?CarbonInterface $now = null): bool
    {
        return ! ($now ?? now())->lessThan($this->starts_at);
    }

    /**
     * Whether the event's lifecycle has closed it: concluded, archived or
     * cancelled (D-RES-15, ADR-0092). The state is the trigger, never the end
     * date or how the event arrived — an imported past event comes in
     * `concluded`, an imported upcoming one stays open until it concludes. An
     * event never reopens, so any one of the three is enough, and archiving
     * alone (a replay re-announces only the current state) closes as well as
     * concluding first does.
     */
    public function isClosed(): bool
    {
        return $this->concluded_at !== null
            || $this->archived_at !== null
            || $this->cancelled_at !== null;
    }

    /**
     * Whether the event took place and is over, which is when its seat plan
     * reads as a record of who was there rather than as an offer: concluded,
     * or past its end while nobody has concluded it yet. A cancelled event did
     * not take place, whatever the date says.
     */
    public function hasEnded(?CarbonInterface $now = null): bool
    {
        if ($this->cancelled_at !== null) {
            return false;
        }

        return $this->concluded_at !== null
            || ! ($now ?? now())->lessThan($this->ends_at);
    }

    public static function forEvent(string $brandId, string $eventId): ?self
    {
        return self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'public_since' => 'datetime',
            'archived_at' => 'datetime',
            'seat_names_public' => 'boolean',
            'seat_names_attendees' => 'boolean',
            'cancelled_at' => 'datetime',
            'concluded_at' => 'datetime',
        ];
    }
}
