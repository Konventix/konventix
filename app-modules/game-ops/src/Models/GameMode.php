<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\GameOps\Database\Factories\GameModeFactory;
use Konventix\GameOps\Enums\Provisioning;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A playable variant of a game (design §4.1). `key` is what a discipline
 * stores as its `game_mode` and never changes once saved; `team_size` is a
 * suggestion Competition's form may prefill (ADR-0062). Provisioning is this
 * mode's (A5, D-GOP-29, D-GOP-32): `none`, `spawnpoint` or `catalogue`. The
 * lease settings belong to `spawnpoint`: which template, how long the lease
 * lives (null for the others). The lead, how many minutes before
 * `scheduled_at` the server is taken (D-GOP-09), is null for a mode that
 * names none: the default lead applies.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $game_id
 * @property string $key
 * @property string $name
 * @property int $team_size
 * @property Provisioning $provisioning
 * @property string|null $spawnpoint_template
 * @property int|null $ttl_seconds
 * @property int|null $lead_minutes
 * @property list<string>|null $server_commands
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
     * The column's own default: a mode nobody gave a provisioning is a
     * Spawnpoint lease, which is what every mode was before the setting.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['provisioning' => 'spawnpoint'];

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
            'provisioning' => Provisioning::class,
            'ttl_seconds' => 'integer',
            'lead_minutes' => 'integer',
            'server_commands' => 'array',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Minutes before `scheduled_at` this mode's server is taken: its own
     * lead, else the module default (`game-ops.default_lead_minutes`).
     */
    public function leadMinutes(): int
    {
        return $this->lead_minutes ?? self::defaultLeadMinutes();
    }

    public static function defaultLeadMinutes(): int
    {
        return (int) config('game-ops.default_lead_minutes', 10);
    }

    protected static function newFactory(): GameModeFactory
    {
        return GameModeFactory::new();
    }
}
