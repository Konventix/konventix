<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A competition as Resources knows it (F3d, D-RES-05, ADR-0004): its name and
 * where its lifecycle stands, so the plan view can say "playing" or
 * "finished" for the seats of its entries without reading Competition's
 * table. Maintained by `Listeners\ProjectCompetition` alone; no factory, a
 * test emits Competition's events rather than inventing a row.
 *
 * The key is the competition's own ULID, so no `HasUlids`: this row never
 * mints an id of its own, and the projection finds it by that key alone.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $name
 * @property string $status
 * @property CarbonImmutable $fact_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ResourceCompetition extends Model
{
    use BelongsToBrand;

    /** Competition's `CompetitionStatus` values this module reads; the others ("draft", "published", "signup_closed") are a field still forming. */
    public const string STATUS_RUNNING = 'running';

    public const string STATUS_FINISHED = 'finished';

    public const string STATUS_CANCELLED = 'cancelled';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'event_id', 'name', 'status', 'fact_at'];

    /** Whether the competition is over for good: nothing after it but a restatement moves it. */
    public function isClosed(): bool
    {
        return in_array($this->status, [self::STATUS_FINISHED, self::STATUS_CANCELLED], true);
    }

    protected function casts(): array
    {
        return [
            'fact_at' => 'datetime',
        ];
    }
}
