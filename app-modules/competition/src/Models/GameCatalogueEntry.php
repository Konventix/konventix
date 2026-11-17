<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One game of GameOps' catalogue as Competition knows it (ADR-0062): what
 * the discipline editor's picker offers. Written only by
 * `Listeners\ProjectGameCatalogue`; `game-ops:announce-catalogue` is the
 * backfill.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $game_id
 * @property string $name
 * @property string $slug
 * @property string|null $icon_media_id
 * @property string $engine
 * @property list<array{key: string, name: string, teamSize: int}> $modes
 * @property CarbonInterface|null $retired_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class GameCatalogueEntry extends Model
{
    use BelongsToBrand, HasUlids;

    protected $table = 'competition_game_catalogue';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'modes' => 'array',
            'retired_at' => 'datetime',
        ];
    }

    /**
     * Whether the game's engine runs game servers (GameOps' `GameEngine`,
     * which Competition must not import, ADR-0004). `manual` (D-GOP-28) does
     * not: no veto, no map pool.
     */
    public function controlsServers(): bool
    {
        return $this->engine !== 'manual';
    }
}
