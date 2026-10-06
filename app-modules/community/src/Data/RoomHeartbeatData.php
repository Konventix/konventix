<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The answer to one presence heartbeat (spec A5): who is in the room, who
 * is on the hub, and the viewer's live state. `leave` is the server telling
 * an open client that this account may no longer read the room — the
 * client closes the room instead of listening on.
 */
#[TypeScript]
final class RoomHeartbeatData extends Data
{
    /**
     * @param  list<ShoutboxPresenceData>  $presence
     * @param  list<ShoutboxPresenceData>  $hub
     */
    public function __construct(
        public readonly bool $leave,

        #[DataCollectionOf(ShoutboxPresenceData::class)]
        public readonly array $presence,

        #[DataCollectionOf(ShoutboxPresenceData::class)]
        public readonly array $hub,
        public readonly ?RoomLiveStateData $state,
    ) {}

    /**
     * The room cannot be read by this account (any longer): nothing to list,
     * nothing to show.
     */
    public static function makeGone(): self
    {
        return new self(true, [], [], null);
    }
}
