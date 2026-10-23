<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\EventStationFactory;
use Konventix\Admission\Enums\StationType;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Admission's read model of a station on an event's hall plan (ADR-0086
 * point 4, D-ADM-09, #620), one row per station, fed by Resources'
 * `StationChanged` (`Listeners\ProjectEventStation`) and never by reading
 * Resources' tables (ADR-0004). **The row's id is the station's id**, so the
 * station id is the one and only key: every read and the upsert go by it, and
 * a rival insert is a primary-key violation on the same value.
 *
 * It keeps every type and every standing (withdrawn, switched off, removed):
 * a checkpoint that names a station keeps the binding when the station leaves
 * the plan, and the Checkpoints tab says "no longer on the plan" from here.
 * A station is **on the plan** — worth showing to a person and worth binding
 * to — while it is published, active and not removed ({@see scopeOffered()}),
 * ADR-0086 point 3's reading, off Admission's own copy.
 *
 * @property string $id the station's id
 * @property string $brand_id
 * @property string $event_id
 * @property string $plan_id
 * @property string $name
 * @property string $type the `StationType` wire value as Resources sent it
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

    protected $table = 'admission_event_stations';

    /**
     * Readable straight after a create that never named it (strict models).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'removed' => false,
    ];

    protected $fillable = [
        'event_id',
        'plan_id',
        'name',
        'type',
        'active',
        'published',
        'removed',
    ];

    /**
     * Stations a person is shown and may bind a door to: published, active and
     * not removed.
     *
     * @param  Builder<EventStation>  $query
     * @return Builder<EventStation>
     */
    public function scopeOffered(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('published'), true)
            ->where($query->qualifyColumn('active'), true)
            ->where($query->qualifyColumn('removed'), false);
    }

    /** Whether the station is on the plan right now (the scope's rule, for a loaded row). */
    public function isOnPlan(): bool
    {
        return $this->published && $this->active && ! $this->removed;
    }

    /** Whether it is a pickup point (the shop sends guests to it, D-COM-25). */
    public function isPickup(): bool
    {
        return $this->type === StationType::Pickup->value;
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
