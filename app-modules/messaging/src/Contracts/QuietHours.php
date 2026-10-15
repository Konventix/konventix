<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

/**
 * The window in which Messaging holds digestable sends, and which other
 * modules honour when they schedule something a person would notice
 * (Support's night pause, D-ESC-04). One definition: `Digests\HoldPolicy`
 * aliases these, and `Digests` itself is not part of the surface a module
 * may import (ArchitectureTest), `Contracts` is.
 */
final class QuietHours
{
    /** First hour of the night, local time (22:00). */
    public const int START_HOUR = 22;

    /** First hour of the day again, local time (08:00). */
    public const int END_HOUR = 8;

    private function __construct() {}
}
