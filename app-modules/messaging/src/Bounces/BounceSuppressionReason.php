<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

/**
 * The two suppression reason codes bounces write (#562 D8). The strings are
 * the contract: Identity names the same two in `UndeliverableReason` and
 * marks accounts for both (D7). `reason_code` stays a free string.
 */
enum BounceSuppressionReason: string
{
    case HardBounce = 'hard_bounce';
    case SoftBounceRepeated = 'soft_bounce_repeated';
}
