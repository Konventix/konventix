<?php

declare(strict_types=1);

namespace Konventix\Competition\Exceptions;

use RuntimeException;

/**
 * A board write refused by name (board design §7.3, §8.5): the desk sees the
 * message on `desk` (`AnswersTheDesk`) rather than a 500.
 */
final class BoardWriteRefusedException extends RuntimeException
{
    public static function eventOver(string $eventId, string $state): self
    {
        return new self(sprintf('Event [%s] is `%s`; its pauses can no longer change.', $eventId, $state));
    }

    public static function agendaOwnsPause(string $pauseId): self
    {
        return new self(sprintf('Pause [%s] comes from the programme; change the programme item instead.', $pauseId));
    }

    public static function calledTooRecently(string $stageId, int $minutesLeft): self
    {
        return new self(sprintf('Stage [%s] was just called to play; the next call is possible in %d minute(s).', $stageId, $minutesLeft));
    }
}
