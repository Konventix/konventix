<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * An event as GameOps knows it (#760, ADR-0004): slug and name for the
 * player's server page, the lifecycle `state` and the event's wall-clock
 * window, which `Servers\ServerTargets` reads to find the events worth
 * probing. Rows exist only through `Listeners\ProjectEventSummary`; no
 * factory, a test emits Event's events instead.
 *
 * `starts_at` and `ends_at` are `Y-m-d H:i:s` on the event's own clock,
 * read with `timezone` (ADR-0027).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $slug
 * @property string|null $name
 * @property string|null $state
 * @property string|null $timezone
 * @property string|null $starts_at
 * @property string|null $ends_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EventSummary extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'game_ops_event_summaries';

    /** @var list<string> */
    protected $fillable = ['event_id', 'slug', 'name', 'state', 'timezone', 'starts_at', 'ends_at'];

    /**
     * The states in which the server page resolves: a draft or announced
     * event is the organizer's workbench, a concluded one has no use for a
     * join link. A null state is "nobody has told us yet", and the answer is
     * no; `event:replay-details --with-state` closes it.
     */
    public const array PLAYABLE_STATES = ['published', 'running'];

    public function isPlayable(): bool
    {
        return $this->name !== null && in_array($this->state, self::PLAYABLE_STATES, true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
