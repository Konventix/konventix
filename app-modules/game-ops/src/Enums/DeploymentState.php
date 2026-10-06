<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * A deployment's lifecycle (spec §4.5, Spawnpoint guide §4.6):
 *
 *     requested → allocating → ready → in_use → releasing → released
 *                     ↘ failed     ↘ failed  ↘ failed / expired
 *
 * `failed` after `ready` means the server was lost (Spawnpoint reported the
 * lease `Failed`, or released it behind our back).
 */
enum DeploymentState: string
{
    case Requested = 'requested';
    case Allocating = 'allocating';
    case Ready = 'ready';
    case InUse = 'in_use';
    case Releasing = 'releasing';
    case Released = 'released';
    case Failed = 'failed';
    case Expired = 'expired';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Released, self::Failed, self::Expired], true);
    }

    /**
     * Whether a server is (or is about to be) held for this deployment.
     */
    public function holdsServer(): bool
    {
        return in_array($this, [self::Allocating, self::Ready, self::InUse], true);
    }
}
