<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A server a match used is gone (spec §5.3): released or expired.
 * Competition clears the connection details it showed.
 */
final readonly class DeploymentDestroyed
{
    public function __construct(
        public string $deploymentId,
        public string $competitionMatchId,
        public string $brandId,
        public string $destroyedAt,
    ) {}
}
