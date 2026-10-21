<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\EventStationFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Commerce's read model of a station on an event's hall plan (ADR-0086,
 * ADR-0087, D-COM-25), one row per station, fed by Resources'
 * `StationChanged` (`ProjectEventStation`) and never by reading Resources'
 * tables (ADR-0004). It keeps every type, not only pickup points, because a
 * station may be retyped: the upsert keyed by `station_id` then simply says
 * it no longer is one.
 *
 * `Fulfillment\PickupPoints` reads it: the pickup point of an event is its
 * one row that is `published`, `active`, not `removed` and of type
 * `pickup` ({@see scopeOffered()}).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $station_id
 * @property string $plan_id
 * @property string $event_id
 * @property string $name
 * @property string $type the `StationType` wire value
 * @property bool $active
 * @property bool $published
 * @property bool $removed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EventStation extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<EventStationFactory> */
    use HasFactory, HasUlids;

    /** The `StationType` wire value of a pickup point (D-COM-25). */
    public const string TYPE_PICKUP = 'pickup';

    protected $table = 'commerce_event_stations';

    /**
     * Readable straight after a create that never named it (strict models).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'removed' => false,
    ];

    protected $fillable = [
        'station_id',
        'plan_id',
        'event_id',
        'name',
        'type',
        'active',
        'published',
        'removed',
    ];

    /**
     * Stations a person is offered — ADR-0086 point 3's "published, active
     * and not deleted", read off Commerce's own copy.
     *
     * @param  Builder<EventStation>  $query
     * @return Builder<EventStation>
     */
    public function scopeOffered(Builder $query): Builder
    {
        return $query->where('published', true)->where('active', true)->where('removed', false);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'published' => 'boolean',
            'removed' => 'boolean',
        ];
    }

    protected static function newFactory(): EventStationFactory
    {
        return EventStationFactory::new();
    }
}
