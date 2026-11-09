<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Konventix\GameOps\Database\Factories\GameFactory;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A title in a brand's catalogue (design §4.1). Competition never reads it:
 * it hears `GameCatalogued` and keeps its own picker (ADR-0062).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $name
 * @property string $slug
 * @property string|null $icon_media_id
 * @property GameEngine $engine
 * @property string|null $client_version the client version players need; null is "latest" (D-GOP-26)
 * @property bool $is_active
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class Game extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<GameFactory> */
    use HasFactory, HasUlids;

    protected $table = 'game_ops_games';

    /**
     * In the order the console lists them. On the admin host the related
     * scope hardens to zero rows, so console reads escape it per relation
     * (`.ai/rules/app-modules-src.md`).
     *
     * @return HasMany<GameMode, $this>
     */
    public function modes(): HasMany
    {
        return $this->hasMany(GameMode::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'engine' => GameEngine::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function newFactory(): GameFactory
    {
        return GameFactory::new();
    }
}
