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
     */
    public function __construct(
        public string $sessionId,
        public array $sides,
        public int $bestOf,
        public array $mapPool,
    ) {}
}
