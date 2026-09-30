<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * An event as Sponsoring knows it (event sponsors design §3, ADR-0004): the
 * name the console page is headed with, the brand an event's selection must
 * stay inside, and the end that decides D-SPO-04 — an inactive sponsor stays
 * on an event that has ended.
 *
 * No lifecycle state on purpose: "ended" is the scheduled end having passed,
 * so an event concluded early by hand shows its inactive sponsors from its
 * scheduled end on.
 *
 * No factory: rows exist only through `Listeners\ProjectEventSummary`, so a
 * test announces `EventCreated` (`sponsoringEvent()`).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $name
 * @property string|null $timezone
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EventSummary extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'sponsoring_event_summaries';

    protected $fillable = ['event_id', 'name', 'timezone', 'starts_at', 'ends_at'];

    /**
     * Whether the event is over at `$now`: from its end instant on,
     * inclusive. An event with no end yet has not ended.
     */
    public function hasEndedAt(CarbonInterface $now): bool
    {
        return $this->ends_at !== null && $this->ends_at->lessThanOrEqualTo($now);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }
}
