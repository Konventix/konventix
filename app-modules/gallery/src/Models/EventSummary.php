<?php

declare(strict_types=1);

namespace Konventix\Gallery\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * An event as Gallery knows it (ADR-0004): name, slug and window, projected
 * from Event's contract events by `Listeners\ProjectEventSummary`. No
 * factory: a test announces `EventCreated`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $name
 * @property string|null $slug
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

    protected $table = 'gallery_event_summaries';

    protected $fillable = ['event_id', 'name', 'slug', 'timezone', 'starts_at', 'ends_at'];

    /**
     * Whether the event is over at `$now`: from its end instant on,
     * inclusive. An event with no end yet has not ended.
     */
    public function hasEnded(CarbonInterface $now): bool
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
