<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * Which way a badge reached the visitor (#759, D-BDG-15, D-BDG-25): printed at
 * the entrance by a station, printed from the console one at a time, printed
 * from the console as a batch, or downloaded by the holder or buyer.
 */
enum BadgeRoute: string
{
    case Entrance = 'entrance';
    case Console = 'console';
    case Batch = 'batch';
    case Download = 'download';
}
