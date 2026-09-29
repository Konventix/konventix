<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/** A competition's slack against its deadline (board design §5.3). */
enum SlackState: string
{
    case Ahead = 'ahead';
    case OnTrack = 'on_track';
    case Behind = 'behind';
    case Critical = 'critical';
}
