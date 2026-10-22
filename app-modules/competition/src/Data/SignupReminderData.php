<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;

/**
 * The payload of the two "signup closes soon" mails (D-CMP-43,
 * `competition.signup-closing-team` and `competition.signup-closing-interest`).
 *
 * `closesAt` is the one formatted string in it, for the reason
 * `RegistrationMailData::$cartHoldExpiresAt` is: a deadline is a date and a
 * clock time on the event's wall clock with its zone named, not a sentence,
 * and the recipient has to read it in the zone the organizer set it for. The
 * Action renders it with the operator's date format (`OperatorDateTimeFormat`)
 * before the mail is queued.
 *
 * `teamName` and `missingPlayers` are set only for the captain's variant: the
 * team that is still short and how many places are open. The interested
 * variant carries neither. `url` is the absolute link to the tournament page.
 */
final class SignupReminderData extends Data
{
    public function __construct(
        public readonly string $competitionName,
        public readonly string $closesAt,
        public readonly ?string $teamName = null,
        public readonly ?int $missingPlayers = null,
        public readonly ?string $url = null,
    ) {}
}
