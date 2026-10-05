<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What stops the viewer posting right now, as sentences in the viewer's own
 * language — the same three fields `ShoutboxWallData` opens a page with.
 * The heartbeat carries it so that a push the browser missed (a dropped
 * socket) is healed on the next beat instead of waiting for a reload (#324).
 */
#[TypeScript]
final class RoomLiveStateData extends Data
{
    public function __construct(
        public readonly ?string $notice,
        public readonly ?string $mute,
        public readonly ?int $retryAfterSeconds,
    ) {}
}
