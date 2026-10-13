<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

/**
 * What one status poll needs, read in one store round trip.
 */
final readonly class WaitingRoomSnapshot
{
    public function __construct(
        public ?int $position,
        public bool $admitted,
        public ?string $intendedUrl,
        public int $depth,
    ) {}
}
