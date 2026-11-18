<?php

declare(strict_types=1);

namespace Konventix\Staffing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Staffing\Database\Factories\CrewMemberFactory;

/**
 * One person on the crew list of one event (#661, D-CRW-02). A row means "this
 * person is crew of this event"; Admission turns that into a ticket without
 * ever reading this table (ADR-0004).
 *
 * `user_id` is a plain ULID: Identity owns users (ADR-0014).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string $user_id
 * @property bool $added_manually
 * @property string|null $added_by_user_id
 * @property string|null $seat_resource_type_id the seating category they sit in (#803), null for none
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CrewMember extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CrewMemberFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['event_id', 'user_id', 'added_manually', 'added_by_user_id', 'seat_resource_type_id'];

    /**
     * @return HasMany<CrewTeamMembership, $this>
     */
    public function teamMemberships(): HasMany
    {
        return $this->hasMany(CrewTeamMembership::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['added_manually' => 'boolean'];
    }

    protected static function newFactory(): CrewMemberFactory
    {
        return CrewMemberFactory::new();
    }
}
