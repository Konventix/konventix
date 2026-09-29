<?php

declare(strict_types=1);

namespace Konventix\Competition\Exceptions;

use Konventix\Competition\Enums\CompetitionStatus;
use RuntimeException;

/**
 * An illegal move on the competition lifecycle (D-CMP-15, design §4).
 *
 * Mirrors `IllegalMatchStateTransitionException` so both state machines read
 * the same way: `CompetitionStatus::allowedTransitions()` is the authority,
 * every lifecycle Action consults it, and this is what it throws.
 */
final class IllegalCompetitionStateTransitionException extends RuntimeException
{
    public static function forTransition(
        string $competitionId,
        CompetitionStatus $from,
        CompetitionStatus $to,
    ): self {
        return new self(sprintf(
            'Competition [%s] cannot transition from [%s] to [%s].',
            $competitionId,
            $from->value,
            $to->value,
        ));
    }

    /**
     * A transition that is legal on the table but refused by a precondition
     * — `start` with no stage generated, or while a roster is incomplete
     * (design §4, §5.4).
     */
    public static function forPrecondition(string $competitionId, string $reason): self
    {
        return new self(sprintf('Competition [%s] cannot start: %s', $competitionId, $reason));
    }

    /**
     * A precondition on `finish` rather than `start` (board design §9.3):
     * the transition itself is legal on the table, but a multi-stage
     * competition's last stage is not done yet (ruling 1 of the board plan).
     */
    public static function forFinishPrecondition(string $competitionId, string $reason): self
    {
        return new self(sprintf('Competition [%s] cannot finish: %s', $competitionId, $reason));
    }

    /**
     * Signup reopened over a drawn bracket would take entries the bracket
     * never draws (design §4, §14; final review, part 1, I4).
     */
    public static function drawnBracketBlocksReopen(string $competitionId): self
    {
        return new self(sprintf(
            'Competition [%s] cannot reopen signup: its bracket is drawn, and new entries would never be drawn into it — reset the draw first.',
            $competitionId,
        ));
    }
}
