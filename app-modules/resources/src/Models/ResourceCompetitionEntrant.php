<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A competition entry as Resources knows it (F3d, D-RES-05, ADR-0004): the
 * team, its name, its roster and the entry's state, so the plan view can put
 * a team and a status on the seats of the people who play — without reading
 * Competition's tables. Maintained by `Listeners\ProjectCompetitionEntrant`
 * alone; no factory, a test emits Competition's events.
 *
 * The key is the entry's own ULID (`resource_admissions`' shape): the
 * projection finds its row by that key and nothing else.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $competition_id
 * @property string $event_id
 * @property string $team_id
 * @property string|null $team_name
 * @property string $state
 * @property list<string> $member_user_ids
 * @property CarbonImmutable $fact_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ResourceCompetitionEntrant extends Model
{
    use BelongsToBrand;

    /** Competition's `EntrantState` values. */
    public const string STATE_INCOMPLETE = 'incomplete';

    public const string STATE_REGISTERED = 'registered';

    public const string STATE_CHECKED_IN = 'checked_in';

    public const string STATE_WITHDRAWN = 'withdrawn';

    public const string STATE_DISQUALIFIED = 'disqualified';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'competition_id', 'event_id', 'team_id', 'team_name', 'state', 'member_user_ids', 'fact_at'];

    /** Whether `$state` is one an entry never leaves (Competition has no reinstatement). */
    public static function isFinalState(?string $state): bool
    {
        return in_array($state, [self::STATE_WITHDRAWN, self::STATE_DISQUALIFIED], true);
    }

    public function hasLeft(): bool
    {
        return self::isFinalState($this->state);
    }

    public function hasMember(string $userId): bool
    {
        return in_array($userId, $this->member_user_ids, true);
    }

    protected function casts(): array
    {
        return [
            'member_user_ids' => 'array',
            'fact_at' => 'datetime',
        ];
    }
}
