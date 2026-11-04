<?php

declare(strict_types=1);

namespace Konventix\Community\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * An event as Community knows it (ADR-0004): that it exists on a brand and,
 * once it concluded or was cancelled, the instant it did. Projected from
 * Event's contract events by `Listeners\ProjectEventSummary`; Community may
 * not read Event's own models. No factory: a test announces `EventCreated`
 * (and `EventConcluded`).
 *
 * `closed_at` is the instant `CloseRoomOnEventClosed` stamps on rooms that
 * exist at that moment, and what `RoomResolver::ensure()` stamps on a room it
 * creates later (retention, spec A7.4).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $name
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EventSummary extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'community_event_summaries';

    // `brand_id`, `name`, the window and `closed_at` are written through `forceFill()` by the
    // projection only (BelongsToBrand's invariant, `.ai/rules/models.md`).
    protected $fillable = ['event_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['closed_at' => 'immutable_datetime', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }
}
