<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

/**
 * What became of one line said into a match's server (spec A4.2):
 * `Unsupported` — nothing to say it through (no handler match, no
 * connection, nothing safe left of the line); `Failed` — the handler did
 * not take it (retried once by `RelayChatLine`).
 */
enum SayOutcome: string
{
    case Sent = 'sent';
    case Unsupported = 'unsupported';
    case Failed = 'failed';
}
