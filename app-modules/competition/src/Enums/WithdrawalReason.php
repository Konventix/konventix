<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * Why an entrant stopped being part of the field (design §5.4, §5.5).
 *
 * A closed set rather than free text: the console groups by it, the
 * participant page explains it in the reader's language, and `EntrantWithdrawn` carries it
 * as a scalar to consumers that have no way to parse a sentence.
 *
 * `IncompleteRoster` is the one the organizer never types — it is written by
 * `DeclineIncompleteEntrant` when a roster that never filled up is dropped at
 * signup close, and it is the reason a slot comes free for somebody else.
 *
 * `TicketLost` is the system's (D-CMP-39): the only player of an entry no
 * longer holds a valid ticket for the event — refunded, cancelled, reduced
 * away, a crew badge released — and holds no other, so
 * `RemoveLostTicketHolder` withdraws the entry. A team that loses one member
 * this way keeps its slot and is not withdrawn.
 */
enum WithdrawalReason: string
{
    case IncompleteRoster = 'incomplete_roster';
    case CaptainWithdrew = 'captain_withdrew';
    case OrganizerWithdrew = 'organizer_withdrew';
    case Disqualified = 'disqualified';
    case TicketLost = 'ticket_lost';

    /**
     * The untranslated catalog-key sentence (#338): for a synchronous,
     * same-request read (`MyTournamentsController`) `label()` below is the
     * right call, but a queued notice (`DeclineIncompleteEntrant` ->
     * `EntrantNoticeData`) must hand this raw sentence on instead and let the
     * `competition.entry-declined` template's `{{ __($detail) }}` translate
     * it in the *recipient's* locale — calling `__()` here would bake in
     * whichever locale the acting request happened to run under.
     */
    public function sentence(): string
    {
        return match ($this) {
            self::IncompleteRoster => 'The team was not complete when signup closed.',
            self::CaptainWithdrew => 'The team withdrew itself.',
            self::OrganizerWithdrew => 'The organizers withdrew the team.',
            self::Disqualified => 'The team was disqualified.',
            self::TicketLost => 'The ticket for the event is no longer valid.',
        };
    }

    /** In the reader's locale (ADR-0068); the English is the catalog key. */
    public function label(): string
    {
        return __($this->sentence());
    }
}
