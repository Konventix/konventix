<?php

declare(strict_types=1);

namespace Konventix\Competition\Exceptions;

use RuntimeException;

/**
 * A board write refused by name (board design §7.3, §8.5): the desk sees the
 * message on `desk` (`AnswersTheDesk`) rather than a 500. The messages are
 * shown to people, so they are catalog lines and carry no ids (#375).
 */
final class BoardWriteRefusedException extends RuntimeException
{
    public static function eventOver(): self
    {
        return new self(__('This event is over; its pauses can no longer change.'));
    }

    public static function planClosed(): self
    {
        return new self(__('This tournament is over; its plan can no longer change.'));
    }

    public static function callClosed(): self
    {
        return new self(__('This tournament is over; nobody can be asked to play any more.'));
    }

    public static function agendaOwnsPause(): self
    {
        return new self(__('This pause comes from the programme; change the programme item instead.'));
    }

    public static function calledTooRecently(int $minutesLeft): self
    {
        return new self(trans_choice(
            '{1} This stage was just called to play; the next call is possible in :count minute.|[2,*] This stage was just called to play; the next call is possible in :count minutes.',
            $minutesLeft,
        ));
    }
}
