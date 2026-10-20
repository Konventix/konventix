<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

/**
 * What became of one mail from the bounce mailbox (#562 §7.2), the
 * `outcome` label of `mail_bounce_messages_total`, and the folder it is
 * moved to. Konventix never deletes from the mailbox (A3).
 */
enum BounceOutcome: string
{
    public const string PROCESSED = 'Processed';

    public const string UNRECOGNISED = 'Unrecognised';

    case Recorded = 'recorded';
    case Duplicate = 'duplicate';
    case Ignored = 'ignored';
    case Unrecognised = 'unrecognised';
    case Unattributed = 'unattributed';
    case Malformed = 'malformed';
    case Oversized = 'oversized';

    public function folder(): string
    {
        return match ($this) {
            self::Recorded, self::Duplicate, self::Ignored => self::PROCESSED,
            default => self::UNRECOGNISED,
        };
    }
}
