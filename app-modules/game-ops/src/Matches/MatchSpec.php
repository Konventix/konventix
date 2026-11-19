<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

/**
 * Everything a handler needs to create a match, in slot order.
 */
final readonly class MatchSpec
{
    /**
     * @param  list<MatchSide>  $sides
     * @param  list<string>  $mapPool
     * @param  list<string>  $serverCommands  the mode's console commands for the game server (#806, D-GOP-40);
     *                                        a handler that cannot run commands ignores them
     */
    public function __construct(
        public string $sessionId,
        public array $sides,
        public int $bestOf,
        public array $mapPool,
        public array $serverCommands = [],
    ) {}
}
