<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

use Carbon\CarbonImmutable;

/**
 * One room's activity as another module may show it (spec A7.2): the newest
 * line's time, an excerpt of at most 80 characters (removed and system
 * lines excluded), the viewer's unread count, who spoke last (`roleOf()` of
 * the newest web line's author, or `system`/`game`), and whether a side has
 * been waiting three minutes for the desk. `roomId` is null for a subject
 * whose room nobody opened yet.
 */
final readonly class RoomActivitySummary
{
    public function __construct(
        public string $subjectId,
        public ?string $roomId,
        public ?CarbonImmutable $lastLineAt,
        public ?string $preview,
        public int $unread,
        public ?string $lastAuthorRole,
        public bool $waitingForDesk,
    ) {}
}
