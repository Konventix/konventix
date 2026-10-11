<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A venue an event happens at, as Resources knows it (ADR-0004: projected
 * from Event's `VenueAssigned`/`VenueUnassigned`/`VenueUpdated`). Only used
 * to validate and offer a plan's venue (#378).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string $venue_id
 * @property string $name
 * @property string|null $city
 * @property bool $is_primary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ResourceEventVenue extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $fillable = ['event_id', 'venue_id', 'name', 'city', 'is_primary'];

    /**
     * The event's venues, primary first.
     *
     * @return Builder<static>
     */
    public static function forEvent(string $brandId, string $eventId): Builder
    {
        return self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->orderByDesc('is_primary')
            ->orderBy('name');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }
}
