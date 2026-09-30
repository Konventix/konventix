<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One sponsor chosen for one event, at a position (event sponsors design
 * D-SPO-03). `event_id` is Event's ULID as a scalar — this module never
 * loads Event's model (ADR-0004).
 *
 * No factory: rows exist only through `SyncEventSponsors`, which replaces an
 * event's whole selection at once; a test that needs a bare row builds one
 * with `new EventSponsor([...])` in its brand.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string $sponsor_id
 * @property int $position
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EventSponsor extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'event_sponsors';

    protected $fillable = ['event_id', 'sponsor_id', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /**
     * @return BelongsTo<Sponsor, $this>
     */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }
}
