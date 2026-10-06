<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Spawnpoint;

use Konventix\GameOps\Models\Deployment;

/**
 * The deployment a Spawnpoint event is about, and how long to wait before
 * looking at the lease: zero for a deployment that already knows its
 * lease id, five seconds for one whose 202 has not been recorded yet.
 */
final readonly class InboxTarget
{
    public function __construct(
        public Deployment $deployment,
        public int $delaySeconds,
    ) {}
}
