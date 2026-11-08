<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Konventix\GameOps\Status\Probes\ProbeSession;

/**
 * A probe that never left the ground (an address that may not be probed):
 * already finished with its failure, so the round treats every target alike.
 */
final class FailedSession extends ProbeSession
{
    public function __construct(string $failure)
    {
        $this->result = ProbeResult::failed($failure);
    }

    public function readable(): void {}
}
