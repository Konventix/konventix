<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * Where a deployment's server came from (D-GOP-05): a Spawnpoint lease, or a
 * hand-run server the desk attached.
 */
enum DeploymentProvider: string
{
    case Spawnpoint = 'spawnpoint';
    case Manual = 'manual';
}
