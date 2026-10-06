<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

/**
 * One side of a match as the handler sees it: the entrant's ULID (TMT2's
 * team passthrough, so swapped sides can never misreport), its display name,
 * and the SteamID64s of the roster members who have one.
 */
final readonly class MatchSide
{
    /**
     * @param  list<string>  $steamIds
     */
    public function __construct(
        public string $entrantId,
        public string $name,
        public array $steamIds,
    ) {}
}
