<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use RuntimeException;
use Throwable;

/**
 * Recording or suppressing a recognised bounce threw (#562 §10.2). Unlike a
 * mail the pipeline cannot read, this one is worth retrying: the collector
 * leaves it where it is, and the next run records it (D15/D16 keep that
 * idempotent). Carries the cause as `previous` and no message text of its own.
 */
final class BounceEffectFailed extends RuntimeException
{
    public function __construct(Throwable $cause)
    {
        parent::__construct('Recording a bounce failed.', 0, $cause);
    }
}
