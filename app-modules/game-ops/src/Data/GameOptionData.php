<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\Game;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A game in a select (the catalogue server dialog's "Game").
 */
#[TypeScript]
final class GameOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $name,
        public readonly ?string $clientVersion = null,
    ) {}

    /**
     * @param  iterable<Game>  $games
     * @return list<self>
     */
    public static function ofModels(iterable $games): array
    {
        $options = [];

        foreach ($games as $game) {
            $options[] = new self((string) $game->getKey(), $game->brand_id, $game->name, $game->client_version);
        }

        return $options;
    }
}
