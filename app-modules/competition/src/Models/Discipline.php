<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Competition\Database\Factories\DisciplineFactory;
use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\LinkedProvider;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * What is being contested (ADR-0024).
 *
 * The ADR's point is that a video game is one *kind* of discipline rather than
 * the only one, so duration, team size and scoring live here uniformly and no
 * consumer needs a null-game fallback chain.
 *
 * `game_id` is the module's single GameOps reference — a plain ULID, null for
 * every kind that is not a video game. The editor picks it from
 * `competition_game_catalogue`, Competition's projection of GameOps'
 * `GameCatalogued` (ADR-0062). `game_mode` is one of that game's mode keys
 * and `map_pool` the maps its veto runs over (GameOps design §9.1, D-GOP-08).
 *
 * `requires_linked_provider` is the linked-account signup rule (design §5.6):
 * a provider everyone who enters or joins a team for this discipline must
 * have linked, checked against `LinkedIdentity`. Null means no requirement.
 *
 * @property string $id
 * @property string $brand_id
 * @property DisciplineKind $kind
 * @property string $name
 * @property string $slug
 * @property string|null $game_id
 * @property string|null $game_mode
 * @property list<string>|null $map_pool
 * @property int $avg_match_minutes
 * @property int $team_size
 * @property bool $allow_draws
 * @property LinkedProvider|null $requires_linked_provider
 * @property GameServerResultMode $game_server_results what a result the game server reports does here by default (spec A8)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Discipline extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<DisciplineFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'kind', 'name', 'slug', 'game_id', 'game_mode', 'map_pool', 'avg_match_minutes', 'team_size', 'allow_draws', 'requires_linked_provider', 'game_server_results',
    ];

    /** A solo discipline is one where a "team" is a single person (D-CMP-13). */
    public function isSolo(): bool
    {
        return $this->team_size === 1;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DisciplineKind::class,
            'map_pool' => 'array',
            'avg_match_minutes' => 'integer',
            'team_size' => 'integer',
            'allow_draws' => 'boolean',
            'requires_linked_provider' => LinkedProvider::class,
            'game_server_results' => GameServerResultMode::class,
        ];
    }

    protected static function newFactory(): DisciplineFactory
    {
        return DisciplineFactory::new();
    }
}
