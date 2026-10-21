<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\EventScheduleFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Commerce's read model of when an event starts (F5c, D-COM-32, ADR-0004):
 * the day-before pickup reminder needs the start, the zone it is promised in
 * and the event's name, and Commerce never reads Event's tables. One row per
 * event, fed by `Listeners\ProjectEventSchedule` from `EventCreated`,
 * `EventRescheduled`, `EventDetailsUpdated` and `EventCancelled`.
 *
 * `starts_at` is the organiser's wall clock in `timezone`, stored exactly as
 * Event stores it (ADR-0027): it is not an instant until read through
 * {@see startsAtInstant()}, which does what `Event::startsAtInstant()` does.
 * A row may be partial (the schedule arrives on a different event than the
 * name), so every fact is nullable and a reader asks {@see isKnown()}.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $name
 * @property Carbon|null $starts_at wall clock in `$timezone`, not an instant
 * @property string|null $timezone IANA zone
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EventSchedule extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<EventScheduleFactory> */
    use HasFactory, HasUlids;

    protected $table = 'commerce_event_schedules';

    /**
     * Readable straight after a create that named none of them (strict
     * models): a partial row is the normal state between two events.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'name' => null,
        'starts_at' => null,
        'timezone' => null,
        'cancelled_at' => null,
    ];

    protected $fillable = [
        'event_id',
        'name',
        'starts_at',
        'timezone',
        'cancelled_at',
    ];

    /**
     * Whether the row knows when the event starts and in which zone.
     */
    public function isKnown(): bool
    {
        return $this->starts_at !== null && $this->timezone !== null && $this->timezone !== '';
    }

    /**
     * The promised local start as a real instant (ADR-0027) — the wall clock
     * read in the event's zone. Null while the schedule is unknown.
     */
    public function startsAtInstant(): ?CarbonImmutable
    {
        if (! $this->isKnown()) {
            return null;
        }

        /** @var Carbon $wallClock */
        $wallClock = $this->starts_at;

        return CarbonImmutable::parse($wallClock->format('Y-m-d H:i:s'), (string) $this->timezone);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function newFactory(): EventScheduleFactory
    {
        return EventScheduleFactory::new();
    }
}
