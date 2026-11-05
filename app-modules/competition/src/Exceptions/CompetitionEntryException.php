<?php

declare(strict_types=1);

namespace Konventix\Competition\Exceptions;

use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\LinkedProvider;
use RuntimeException;

/**
 * Thrown when a team cannot enter a competition. Named causes because a
 * player told "you cannot sign up" deserves to know whether signup is shut,
 * they are already in, they play for another team of the same contest
 * (D-CMP-48) or they hold no ticket in their own name (D-CMP-40).
 *
 * **Two audiences, two languages** (ADR-0001). The message is English, for
 * the console, the log and the tests. Every cause a participant can reach
 * also carries a German sentence, `participantMessage()`, which the
 * participant controllers show instead. That sentence names no ULID and no
 * design section. A cause only the console reaches has no German sentence
 * and falls back to a generic one, so a participant never reads English even
 * if one of them turns up on their side later.
 *
 * The join form stays opaque: `unknownInviteCode()` answers with
 * `joinRefusal()`, the same sentence `TeamJoinController` gives for every
 * other refusal of a join, so the form cannot tell a guesser whether a code
 * exists.
 */
final class CompetitionEntryException extends RuntimeException
{
    /**
     * The German sentence for a participant, or null for a console-only
     * cause.
     */
    private ?string $participantMessage = null;

    /**
     * The sentence for the person at the desk, in English and without a ULID
     * or a design reference (#680). Set only on the causes an organizer's
     * "Add an entry" can meet; every other cause reads as its message.
     */
    private ?string $deskMessage = null;

    /**
     * Set only by `linkedAccountMissing()`, so that a caller can answer that
     * one refusal in its own words (a German sentence and a link on a
     * participant page) without parsing the message.
     */
    private ?LinkedProvider $missingProvider = null;

    /** @var list<string> */
    private array $missingUserIds = [];

    /**
     * Set only by `alreadyPlayingElsewhere()`: who it is, and the team they
     * already play for, so the console can name both (the participant side
     * names nobody).
     */
    private ?string $playingElsewhereUserId = null;

    private ?string $playingElsewhereTeamId = null;

    /**
     * The people who have not linked the provider a competition's discipline
     * requires (design §5.6). On entry these are every roster member without
     * the link; on a join, the one person joining.
     *
     * @param  list<string>  $userIds
     */
    public static function linkedAccountMissing(array $userIds, LinkedProvider $provider, string $competitionId): self
    {
        $exception = new self(sprintf(
            'User(s) [%s] have not linked a %s account, which competition [%s] requires of everyone on its '
            .'rosters (design §5.6).',
            implode(', ', $userIds),
            $provider->label(),
            $competitionId,
        ));

        $exception->missingProvider = $provider;
        $exception->missingUserIds = $userIds;
        // The participant controllers answer this cause in their own words,
        // with names and the settings link; this is the fallback.
        $exception->participantMessage = __('This tournament needs a linked :provider account for everyone on the team.', [
            'provider' => $provider->label(),
        ]);

        return $exception;
    }

    /**
     * The provider this refusal is about, or null when the refusal has a
     * different cause.
     */
    public function missingLinkedProvider(): ?LinkedProvider
    {
        return $this->missingProvider;
    }

    /**
     * @return list<string>
     */
    public function usersMissingTheLink(): array
    {
        return $this->missingUserIds;
    }

    /**
     * What a participant is told (ADR-0001): the cause in German, or a
     * generic German sentence for a cause only the console should reach.
     */
    public function participantMessage(): string
    {
        return $this->participantMessage
            ?? __('That did not work. Reload the page and try again.');
    }

    /**
     * What the organizer is told (console copy is English): a plain sentence
     * where the cause has one, else the message.
     */
    public function deskMessage(): string
    {
        return $this->deskMessage ?? $this->getMessage();
    }

    /**
     * The one answer the join form gives to every refusal but the
     * linked-account rule (design §5.2, §5.6). It says what the possible
     * reasons are without saying which one applies, so a guessed code tells
     * the guesser nothing.
     */
    public static function joinRefusal(): string
    {
        return __('This code does not work — it is unknown, the team is full, you already play in this tournament, you have no ticket in your own name for this event, or signup has closed.');
    }

    /**
     * A refusal a participant can reach: the English message for the console
     * and the log, the German one for the participant's page.
     */
    private static function refusal(string $message, string $participantMessage): self
    {
        $exception = new self($message);
        $exception->participantMessage = $participantMessage;

        return $exception;
    }

    public static function signupClosed(string $competitionId): self
    {
        return self::refusal(
            sprintf('Signup for competition [%s] is not open.', $competitionId),
            __('Signup for this tournament is not open.'),
        );
    }

    /**
     * §5.3's list is for finding a team, which ends when the competition
     * starts: interest is taken while it is `Published` or `SignupClosed`
     * (where §5.4 fills incomplete rosters from the list), and not once it
     * is `Running`, `Finished` or `Cancelled` (final review, part 2, M4).
     */
    public static function interestClosed(string $competitionId, string $status): self
    {
        return self::refusal(
            sprintf('Competition [%s] is `%s` and takes no more interest.', $competitionId, $status),
            __('You can no longer register interest in this tournament: it has already started or is over.'),
        );
    }

    public static function alreadyEntered(string $competitionId, string $teamId): self
    {
        return self::refusal(
            sprintf('Team [%s] is already entered in competition [%s].', $teamId, $competitionId),
            __('Your team is already signed up for this tournament.'),
        );
    }

    /**
     * D-CMP-40: the gate is a non-revoked admission in the person's own name.
     * The tag `D-CMP-05` stays in the message because the earlier rule's
     * tests pin it; the amendments are named beside it.
     */
    public static function noTicketInOwnName(string $userId, string $eventId): self
    {
        $exception = self::refusal(
            sprintf(
                'User [%s] holds no admission in their own name for event [%s]; a ticket in one\'s own name '
                .'entitles someone to enter, a registration alone does not (D-CMP-05, amended by #330 and D-CMP-40).',
                $userId,
                $eventId,
            ),
            __('This needs a ticket in your own name for the event – for you and for everyone on the team.'),
        );
        $exception->deskMessage = __('This person holds no ticket in their own name for the event.');

        return $exception;
    }

    /**
     * D-CMP-48: one live entry per person per competition. A person who
     * already plays for another team that holds a slot in the same
     * competition cannot enter, join or be added for a second one. The
     * participant sentence names nobody: telling a captain which team a
     * player belongs to would leak a roster.
     */
    public static function alreadyPlayingElsewhere(string $userId, string $competitionId, string $teamId): self
    {
        $exception = self::refusal(
            sprintf(
                'User [%s] already plays for team [%s] in competition [%s]; a person has one live entry per '
                .'competition (D-CMP-48).',
                $userId,
                $teamId,
                $competitionId,
            ),
            __('Someone on this team already plays for another team in this tournament. Everyone can play for one team per tournament.'),
        );

        $exception->playingElsewhereUserId = $userId;
        $exception->playingElsewhereTeamId = $teamId;

        return $exception;
    }

    /** The person behind a D-CMP-48 refusal, or null for any other cause. */
    public function playerAlreadyPlayingElsewhere(): ?string
    {
        return $this->playingElsewhereUserId;
    }

    /** The team that person already plays for, or null for any other cause. */
    public function teamAlreadyPlayedFor(): ?string
    {
        return $this->playingElsewhereTeamId;
    }

    public static function teamsAtDifferentEvents(string $fromTeamId, string $toTeamId): self
    {
        return new self(sprintf(
            'Teams [%s] and [%s] belong to different events; a team is per event (D-CMP-14), so there is '
            .'no move between them.',
            $fromTeamId,
            $toTeamId,
        ));
    }

    public static function competitionFull(string $competitionId, int $maxEntrants): self
    {
        $exception = self::refusal(
            sprintf(
                'Competition [%s] already holds its limit of %d entrants; an incomplete roster holds a slot '
                .'too until it is filled or declined (design §5.4).',
                $competitionId,
                $maxEntrants,
            ),
            __('This tournament is full: all :max slots are taken.', ['max' => (string) $maxEntrants]),
        );
        $exception->deskMessage = __('The competition is full: all :max slots are taken, an incomplete team included.', ['max' => (string) $maxEntrants]);

        return $exception;
    }

    /**
     * #680: the desk adds an entry while a competition is published or its
     * signup is closed, and before a bracket is drawn. A draft has no field
     * yet, a running or finished one has a bracket, a cancelled one has no
     * future. Console only, so the sentence is the desk's.
     */
    public static function entryNotOpenToTheDesk(string $competitionId, string $status): self
    {
        $exception = new self(sprintf(
            'Competition [%s] is `%s`; the desk adds an entry while it is published or its signup is closed (#680).',
            $competitionId,
            $status,
        ));
        $exception->deskMessage = __('An entry can only be added while the competition is published or its signup is closed; this one is :status.', [
            'status' => CompetitionStatus::tryFrom($status)?->label() ?? $status,
        ]);

        return $exception;
    }

    /** #680: once any stage is drawn, the field is the bracket's; the desk resets the draw first. */
    public static function bracketAlreadyDrawn(string $competitionId): self
    {
        $exception = new self(sprintf(
            'Competition [%s] has a drawn bracket; no entry is added behind it (#680).',
            $competitionId,
        ));
        $exception->deskMessage = __('The bracket is already drawn, so no entry can be added. Reset the draw first.');

        return $exception;
    }

    public static function emptyRoster(string $teamId): self
    {
        return self::refusal(
            sprintf('Team [%s] has nobody on it; an empty roster cannot enter anything.', $teamId),
            __('There is nobody on this team. An empty team cannot enter.'),
        );
    }

    public static function unknownInviteCode(string $code): self
    {
        return self::refusal(
            sprintf('No team of this event uses the invite code [%s].', $code),
            self::joinRefusal(),
        );
    }

    public static function alreadyOnTeam(string $userId, string $teamId): self
    {
        return self::refusal(
            sprintf('User [%s] is already on team [%s].', $userId, $teamId),
            __('You are already playing on a team in this tournament.'),
        );
    }

    public static function rosterFull(
        string $teamId,
        string $competitionId,
        int $teamSize,
        int $rosterSize,
    ): self {
        return self::refusal(
            sprintf(
                'Team [%s] would field %d player(s), and competition [%s] allows %d — there are no substitutes '
                .'in this slice (design §5.2). The bound is per competition: a roster is refused when any '
                .'contest the team holds a slot in could not field it.',
                $teamId,
                $rosterSize,
                $competitionId,
                $teamSize,
            ),
            __('With :count people the team would be too big: one of its tournaments allows at most :size per team.', [
                'count' => (string) $rosterSize,
                'size' => (string) $teamSize,
            ]),
        );
    }

    public static function notOnTeam(string $userId, string $teamId): self
    {
        return new self(sprintf('User [%s] is not on team [%s].', $userId, $teamId));
    }

    public static function notTheCaptain(string $userId, string $teamId): self
    {
        return self::refusal(
            sprintf('User [%s] does not captain team [%s].', $userId, $teamId),
            __('Only the team captain can do that.'),
        );
    }

    public static function entrantNotIncomplete(string $entrantId): self
    {
        return new self(sprintf(
            'Entrant [%s] is not incomplete; only an incomplete roster is filled up or declined (design §5.4).',
            $entrantId,
        ));
    }

    public static function entrantAlreadyLeft(string $entrantId): self
    {
        return self::refusal(
            sprintf('Entrant [%s] has already withdrawn or been disqualified.', $entrantId),
            __('This entry has already been withdrawn or disqualified.'),
        );
    }

    public static function competitionOver(string $competitionId): self
    {
        // Also what a captain's withdrawal hears once the competition is
        // `Running` (`WithdrawEntrant`), which is why the German sentence
        // covers "has begun" as well as "is over".
        return self::refusal(
            sprintf(
                'Competition [%s] is finished or cancelled; its field is history and does not change.',
                $competitionId,
            ),
            __('This tournament has already started or is over. Only the organizers can change that now.'),
        );
    }

    public static function wrongEvent(string $competitionId, string $teamId): self
    {
        return self::refusal(
            sprintf(
                'Team [%s] belongs to a different event than competition [%s]; teams are per event (D-CMP-14).',
                $teamId,
                $competitionId,
            ),
            __('This team belongs to a different event than the tournament.'),
        );
    }

    public static function selfServiceCheckInClosed(string $competitionId): self
    {
        return self::refusal(
            sprintf(
                'Competition [%s] is not accepting a self-service check-in right now: either the mode is not '
                .'`self_service`, or the window before `starts_at` has not opened or has closed at start '
                .'(design §6). The desk can always check a team in.',
                $competitionId,
            ),
            __('Self check-in is not available for this tournament right now. The organizers can check you in at any time.'),
        );
    }

    public static function entrantNotCheckable(string $entrantId, string $state): self
    {
        return self::refusal(
            sprintf(
                'Entrant [%s] is `%s`; only a registered entrant is checked in — an incomplete roster is '
                .'resolved first (design §5.4), and one that left the field does not come back.',
                $entrantId,
                $state,
            ),
            __('This entry cannot be checked in: only a complete team that is still in the tournament is checked in.'),
        );
    }

    public static function entrantNotCheckedIn(string $entrantId): self
    {
        return new self(sprintf('Entrant [%s] is not checked in; there is nothing to undo.', $entrantId));
    }

    /**
     * The missing people are named, not identified. The message is shown to
     * whoever pressed the button, in two audiences' words (ADR-0065): the
     * English message is the desk's and the log's, and names them by display
     * name, because the desk has a queue behind it; the German sentence is a
     * captain's on `/my/tournaments`, and names them by handle. The caller
     * resolves both through `ParticipantProfile` first: a ULID on screen tells
     * nobody who is still outside, and is a handle to probe at worst.
     *
     * @param  list<string>  $missingNames  Display names, in roster order — the desk's.
     * @param  list<string>  $missingHandles  `@handle` or the neutral placeholder, in the same order — the participant's.
     */
    public static function rosterNotAtTheDoor(string $entrantId, array $missingNames, array $missingHandles): self
    {
        return self::refusal(
            sprintf(
                'Entrant [%s] cannot be checked in: this competition requires every roster member at the '
                .'event door, and %d of them (%s) have not been scanned in (design §6).',
                $entrantId,
                count($missingNames),
                implode(', ', $missingNames),
            ),
            __('Check-in opens once everyone on the team has been through the entrance. Not admitted yet: :names.', [
                'names' => implode(', ', $missingHandles),
            ]),
        );
    }
}
