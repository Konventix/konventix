<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A game was saved (design §5.3, ADR-0062): identity and modes, nothing
 * else — no durations, no signup rules. Competition projects its discipline
 * picker from it; `teamSize` is a suggestion its form may prefill.
 * Re-emitted for the whole catalogue by `game-ops:announce-catalogue`, so a
 * consumer upserts on `gameId`.
 */
final readonly class GameCatalogued
{
    /**
     * @param  list<array{key: string, name: string, teamSize: int}>  $modes
     */
    public function __construct(
        public string $gameId,
        public string $brandId,
        public string $name,
        public string $slug,
        public ?string $iconMediaId,
        public string $engine,
        public array $modes,
    ) {}
}
