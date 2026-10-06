<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A game was deactivated (design §5.3). A discipline that already points at
 * it keeps the reference; the picker stops offering it.
 */
final readonly class GameRetired
{
    public function __construct(
        public string $gameId,
        public string $brandId,
    ) {}
}
