<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

/**
 * Spawnpoint's lease phases, spelled as the API spells them:
 * `Pending → Allocating → Ready → Released | Expired`, `Allocating → Failed`.
 */
enum LeasePhase: string
{
    case Pending = 'Pending';
    case Allocating = 'Allocating';
    case Ready = 'Ready';
    case Released = 'Released';
    case Expired = 'Expired';
    case Failed = 'Failed';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Released, self::Expired, self::Failed], true);
    }
}
