<?php

declare(strict_types=1);

namespace Konventix\Staffing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Staffing\Database\Factories\EventSummaryFactory;

/**
 * Staffing's copy of what it needs from an event (design §3.1): name and
 * slug for headings, timezone and days for the roster grouping, the span for
 * validating shifts. Rows exist only through `Listeners\ProjectEventSummary`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $slug
 * @property string|null $name
 * @property string|null $timezone
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property string|null $state
 * @property array<int, mixed>|null $days
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EventSummary extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<EventSummaryFactory> */
    use HasFactory, HasUlids;

    protected $table = 'staffing_event_summaries';

    protected $fillable = ['event_id', 'slug', 'name', 'timezone', 'starts_at', 'ends_at', 'state', 'days'];

    public function eventTimezone(): string
    {
        return $this->timezone ?? (string) config('app.timezone');
    }

    /**
     * @return list<array{day_id: string, date: string, sequence: int, label: string|null}>
     */
    public function programmeDays(): array
    {
        $days = [];

        foreach ($this->days ?? [] as $day) {
            if (! is_array($day) || ! is_string($day['day_id'] ?? null) || ! is_string($day['date'] ?? null)) {
                continue;
            }

            $days[] = [
                'day_id' => $day['day_id'],
                'date' => $day['date'],
                'sequence' => (int) ($day['sequence'] ?? 0),
                'label' => is_string($day['label'] ?? null) ? $day['label'] : null,
            ];
        }

        usort($days, static fn (array $a, array $b): int => $a['sequence'] <=> $b['sequence']);

        return $days;
    }

    /** The day whose calendar date the instant falls on in the event timezone, or null outside the calendar. */
    public function dayCovering(CarbonImmutable $instant): ?string
    {
        $date = $instant->setTimezone($this->eventTimezone())->toDateString();

        foreach ($this->programmeDays() as $day) {
            if ($day['date'] === $date) {
                return $day['day_id'];
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['days' => 'array', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): EventSummaryFactory
    {
        return EventSummaryFactory::new();
    }
}
