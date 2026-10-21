<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Konventix\Community\Enums\ConnectionStatus;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the room's presence list (design §5): the two composing axes
 * side by side. `status` is the ephemeral connection axis from Redis;
 * `checkedIn` is the durable admission badge from `community_event_presence`
 * — displayed, never enforced (ADR-0067 decision 2).
 *
 * Only people active in the room have a row (`WallReader::presence()`,
 * ADR-0064), so `status` is `online` or `away` in practice. The row carries
 * no account ULID: the list is display only; `ref` is the opaque per-room
 * handle a live delta is keyed by (`PresenceRef`).
 *
 * **A person is a handle, never a name** (ADR-0065 point 4, D-CMM-09):
 * `username` is the `@username`, null for an account Community has not heard
 * of yet (the client prints a neutral placeholder). `displayName` is for the
 * operator console alone (ADR-0029) and `Optional`: a participant's list, a
 * heartbeat answer and a `presence.changed` delta carry no such key.
 */
#[TypeScript]
final class ShoutboxPresenceData extends Data
{
    public function __construct(
        public readonly ?string $username,
        public readonly ConnectionStatus $status,
        public readonly bool $checkedIn,
        public readonly string $ref,
        public readonly string|Optional|null $displayName = new Optional,
    ) {}
}
