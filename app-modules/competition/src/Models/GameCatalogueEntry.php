<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Competition\Data\ModeCapabilities;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One game of GameOps' catalogue as Competition knows it (ADR-0062): what
 * the discipline editor's picker offers. Written only by
 * `Listeners\ProjectGameCatalogue`; `game-ops:announce-catalogue` is the
 * backfill.
 *
 * `engine` is kept for display only. What a mode offers is read through
 * `capabilities()` (A2, #780), never from the engine string.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $game_id
 * @property string $name
 * @property string $slug
 * @property string|null $icon_media_id
 * @property string $engine
 * @property list<array{key: string, name: string, teamSize: int, capabilities?: array<string, mixed>}> $modes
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
     * What the given mode of this game offers, as GameOps published it
     * (A2, #780). A mode the game does not have, no mode at all, and a mode
     * projected before capabilities existed offer nothing: no automation,
     * no map rule, no account (fail closed, review §6).
     */
    public function capabilities(?string $modeKey): ModeCapabilities
    {
        if ($modeKey === null) {
            return ModeCapabilities::none();
        }

        foreach ($this->modes as $mode) {
            if ($mode['key'] === $modeKey) {
                return ModeCapabilities::ofProjected($mode['capabilities'] ?? null);
            }
        }

        return ModeCapabilities::none();
    }

    /**
     * The capabilities of a brand's game and mode as Competition knows them;
     * an unknown game offers nothing. Outside the brand scope: a schedule
     * may be written from a queue worker or the admin host (ADR-0029).
     */
    public static function capabilitiesFor(string $brandId, ?string $gameId, ?string $modeKey): ModeCapabilities
    {
        if ($gameId === null || $modeKey === null) {
            return ModeCapabilities::none();
        }

        $entry = self::withoutBrandScope()->forBrand($brandId)->where('game_id', $gameId)->first();

        return $entry instanceof self ? $entry->capabilities($modeKey) : ModeCapabilities::none();
    }
}
