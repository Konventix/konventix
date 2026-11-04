<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * What a label station's client says about its printer (label-station#3).
 * `unknown` is the client's honest answer when CUPS gives none; a station that
 * never reported has no state at all (null), which the console also shows as
 * unknown.
 */
enum PrinterState: string
{
    case Idle = 'idle';
    case Printing = 'printing';
    case Stopped = 'stopped';
    case Unknown = 'unknown';
}
