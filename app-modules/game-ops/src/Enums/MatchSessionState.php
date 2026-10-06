<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * A match session's lifecycle (spec §4.4):
 *
 *     waiting → provisioning → configuring → live → ended
 *     failed ⇄ provisioning (desk retry), cancelled from every non-terminal
 *
 * Beyond the drawing: `waiting|failed → configuring` (a manual server, or
 * "configure anyway" on a held server) and `failed → waiting` (a never-live
 * session re-announced with a fixed map pool). `ended`/`cancelled` are
 * terminal; only `SessionTransitions::reopen()` leaves them.
 */
enum MatchSessionState: string
{
    case Waiting = 'waiting';
    case Provisioning = 'provisioning';
    case Configuring = 'configuring';
    case Live = 'live';
    case Ended = 'ended';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    public function isTerminal(): bool
    {
        return $this === self::Ended || $this === self::Cancelled;
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Waiting => [self::Provisioning, self::Configuring, self::Failed, self::Cancelled],
            self::Provisioning => [self::Configuring, self::Failed, self::Cancelled],
            self::Configuring => [self::Live, self::Failed, self::Cancelled],
            self::Live => [self::Ended, self::Failed, self::Cancelled],
            self::Failed => [self::Provisioning, self::Configuring, self::Waiting, self::Cancelled],
            self::Ended, self::Cancelled => [],
        }, true);
    }
}
