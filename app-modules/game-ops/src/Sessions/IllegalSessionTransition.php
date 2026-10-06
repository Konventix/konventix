<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Enums\MatchSessionState;
use LogicException;

/**
 * A session was asked to move somewhere its lifecycle does not allow. A
 * `LogicException`: the console catches it and tells the desk the session
 * moved on meanwhile.
 */
final class IllegalSessionTransition extends LogicException
{
    public static function between(MatchSessionState $from, MatchSessionState $to): self
    {
        return new self("A match session cannot move from {$from->value} to {$to->value}.");
    }
}
