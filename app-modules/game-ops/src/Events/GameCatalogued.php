<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A game was saved (design §5.3, ADR-0062): identity and modes, nothing
 * else — no durations, no signup rules. Competition projects its discipline
 * picker from it; `teamSize` is a suggestion its form may prefill.
 * Re-emitted for the whole catalogue by `game-ops:announce-catalogue`, so a
 * consumer upserts on `gameId`.
 *
 * Each mode carries its `capabilities` (A2, #780): what the engine
 * definition says the mode offers (`EngineDefinition::capabilities()`), so
 * a consumer never has to read `engine` to know whether a match is run on a
 * server, needs maps or needs Steam (CONTRACT-01). Additive: a consumer that
 * reads only `key`, `name` and `teamSize` keeps working. `engine` stays for
 * display and old consumers.
 */
final readonly class GameCatalogued
{
    /**
     * @param  list<array{key: string, name: string, teamSize: int, capabilities: array{automated: bool, reportsResults: bool, maps: string, sides: int|null, requiredAccount: string|null, joinScheme: string|null}}>  $modes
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
