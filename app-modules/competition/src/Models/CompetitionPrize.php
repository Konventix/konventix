<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One prize of a competition (competition sponsors and prizes design
 * D-CSP-02): a placement label ("1. Platz", "Bester Headshot"), the prize
 * text, an optional description, picture (a media-library ULID) and sponsor
 * (Sponsoring's ULID as a scalar — ADR-0004). Nothing reads it to decide
 * anything (D-CSP-03).
 *
 * No factory: rows exist only through `SaveCompetitionPrizes`, which
 * replaces a competition's whole list at once.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $competition_id
 * @property int $position
 * @property string $placement
 * @property string $prize
 * @property string|null $description
 * @property string|null $image_media_id
 * @property string|null $sponsor_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CompetitionPrize extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'competition_prizes';

    protected $fillable = ['competition_id', 'position', 'placement', 'prize', 'description', 'image_media_id', 'sponsor_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
