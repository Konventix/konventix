<?php

declare(strict_types=1);

namespace Konventix\Community\Presence;

/**
 * What a heartbeat or a leave did to a presence set — the only things the
 * room channel is told about. A refresh of an unchanged member is not one.
 */
enum PresenceChange: string
{
    case Joined = 'joined';
    case StatusChanged = 'status';
    case Left = 'left';
}
