<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One sponsor chosen for one competition, at a position (competition
 * sponsors and prizes design §3) — `EventSponsor`'s twin. `competition_id`
 * is Competition's ULID as a scalar (ADR-0004).
 *
 * No factory: rows exist only through `SyncCompetitionSponsors`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $competition_id
 * @property string $sponsor_id
 * @property int $position
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CompetitionSponsor extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'competition_sponsors';

    protected $fillable = ['competition_id', 'sponsor_id', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
