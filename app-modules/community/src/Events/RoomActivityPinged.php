<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

/**
 * A line was stored in a competition or match room (spec A7.2): "room X
 * changed", ids and a time only — no text, no author. Competition
 * rebroadcasts it to the desk inbox's channel; Community does not know desk
 * channels. Dispatched after commit through `PushAfterCommit`, so a failing
 * listener never reaches the posting path; never for event rooms (the
 * shoutbox has its own desk).
 */
final readonly class RoomActivityPinged
{
    public function __construct(
        public string $roomId,
        public string $brandId,
        public string $kind,
        public string $subjectId,
        public string $at,
    ) {}
}
