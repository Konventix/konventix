<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Konventix\GameOps\Servers\ServerTargets;

/**
 * The poll's target source: what `ServerTargets` says is worth probing now
 * (catalogue servers of a running or soon starting event, live match
 * deployments).
 */
final class CurrentTargets implements ProbeTargetSource
{
    public function __construct(private readonly ServerTargets $targets) {}

    public function targets(): array
    {
        return $this->targets->current();
    }
}
