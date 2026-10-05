<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\GameOps\Database\Factories\GameModeFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A playable variant of a game (design §4.1). `key` is what a discipline
 * stores as its `game_mode` and never changes once saved; `team_size` is a
 * suggestion Competition's form may prefill (ADR-0062). The provisioning
 * settings are this mode's: which Spawnpoint template, how long the lease
 * lives, and how many minutes before `scheduled_at` it is taken (D-GOP-09).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $game_id
 * @property string $key
 * @property string $name
 * @property int $team_size
 * @property string $spawnpoint_template
 * @property int $ttl_seconds
 * @property int $lead_minutes
 * @property int $sort_order
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class GameMode extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<GameModeFactory> */
    use HasFactory, HasUlids;

    protected $table = 'game_ops_game_modes';

    /**
     * @return BelongsTo<Game, $this>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'team_size' => 'integer',
            'ttl_seconds' => 'integer',
            'lead_minutes' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    protected static function newFactory(): GameModeFactory
    {
        return GameModeFactory::new();
    }
}
