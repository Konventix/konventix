<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Konventix\GameOps\Servers\ProbeTarget;

/**
 * What the poll asks "which servers are worth probing right now" (catalogue
 * servers of a running or soon starting event, running match deployments).
 * Answered by `ServerTargets` (slice 1); a seam of its own so the poll and
 * its tests do not depend on how the answer is found.
 */
interface ProbeTargetSource
{
    /** @return list<ProbeTarget> */
    public function targets(): array;
}
