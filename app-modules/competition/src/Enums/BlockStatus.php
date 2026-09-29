<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/** A block's state on the board (board design §5.3). */
enum BlockStatus: string
{
    case NotStarted = 'not_started';
    case Running = 'running';
    case Stalled = 'stalled';
    case Done = 'done';
}
