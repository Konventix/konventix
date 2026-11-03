<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

/**
 * The bounds of a chain (D-ESC-03, carried over from Support's
 * `EscalationStage`): stage 1 may be immediate, later stages wait at least
 * five minutes, nothing waits longer than a week. New stages default to 0,
 * 30 and 240 minutes.
 */
final class ChainLimits
{
    public const int FIRST_MIN_DELAY = 0;

    public const int MIN_DELAY = 5;

    public const int MAX_DELAY = 10080;

    public const int DEFAULT_SECOND_DELAY = 30;

    public const int DEFAULT_LATER_DELAY = 240;

    public const int MAX_STAGES = 10;

    private function __construct() {}
}
