<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use RuntimeException;

/**
 * A mailbox-level failure (#562 §10.1). The message names the reason only —
 * never the host, the username or the library's own message, which may echo
 * either — so it is safe to log and to count.
 */
final class BounceInboxUnavailable extends RuntimeException
{
    /** The `reason` label of `mail_bounce_collector_failures_total`. */
    public const array REASONS = ['connect', 'auth', 'folder', 'move', 'other'];

    public function __construct(public readonly string $reason)
    {
        parent::__construct('The bounce mailbox is unavailable: '.$reason.'.');
    }
}
