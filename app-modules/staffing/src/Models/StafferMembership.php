<?php

declare(strict_types=1);

namespace Konventix\Staffing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Staffing\Database\Factories\StafferMembershipFactory;

/**
 * An account's membership of one brand, with its per-brand avatar (design
 * §3.1). Rows exist only through `Listeners\ProjectStafferMembership`,
 * which stamps `brand_id` from the event payload (ADR-0010).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $user_id
 * @property string|null $avatar_url
 * @property CarbonImmutable|null $first_seen_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StafferMembership extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<StafferMembershipFactory> */
    use HasFactory, HasUlids;

    protected $table = 'staffer_memberships';

    protected $fillable = ['user_id', 'avatar_url', 'first_seen_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime'];
    }

    protected static function newFactory(): StafferMembershipFactory
    {
        return StafferMembershipFactory::new();
    }
}
