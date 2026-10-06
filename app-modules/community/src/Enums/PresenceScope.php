<?php

declare(strict_types=1);

namespace Konventix\Community\Enums;

/**
 * Where a presence heartbeat says the person is: looking at the room
 * itself, or on the live hub page (`/live`) where the shoutbox card sits.
 * Only the event room has a hub group; competition and match rooms never
 * list hub visitors (spec A5).
 */
enum PresenceScope: string
{
    case Room = 'room';
    case Hub = 'hub';
}
