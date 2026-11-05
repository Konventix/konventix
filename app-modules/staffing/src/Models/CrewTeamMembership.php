<?php

declare(strict_types=1);

namespace Konventix\Staffing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Staffing\Database\Factories\CrewTeamMembershipFactory;

/**
 * A cell of the crew matrix (#661): one crew member in one team, with what they
 * do there as free text (D-CRW-04). The function grants no right and nothing
 * branches on it.
 *
 * `from_shift` is true while the cell exists only because a shift of the team
 * put the person there; the lead editing the cell makes it theirs.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $crew_member_id
 * @property string $team_id
 * @property string|null $function
 * @property bool $from_shift
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CrewTeamMembership extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CrewTeamMembershipFactory> */
    use HasFactory, HasUlids;

    public const int FUNCTION_MAX = 60;

    protected $fillable = ['crew_member_id', 'team_id', 'function', 'from_shift'];

    /**
     * @return BelongsTo<CrewMember, $this>
     */
    public function crewMember(): BelongsTo
    {
        return $this->belongsTo(CrewMember::class);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['from_shift' => 'boolean'];
    }

    protected static function newFactory(): CrewTeamMembershipFactory
    {
        return CrewTeamMembershipFactory::new();
    }
}
