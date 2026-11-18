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
 * **The join form names the reason once the code matches a team** (D-CMP-60,
 * #776, superseding the one-sentence rule of design §5.2). An unknown code
 * gets one short sentence that says nothing about any team
 * (`unknownInviteCode()`, `joinRefusal()`); a code that matches a team is
 * answered by `joinMessage()`, which names the competition where there is
 * one. A code has 40 bits and the join is throttled per account, so guessing
 * one is not a realistic way to learn who plays where.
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
     * What the join form says about this cause (D-CMP-60): the kind of
     * refusal, the competition it concerns and the numbers in the sentence.
     * Set only on the causes a join can meet.
     */
    private ?string $joinKind = null;

    private ?string $joinCompetitionId = null;

    private ?string $joinCompetitionName = null;

    private ?int $joinTeamSize = null;

    private bool $teamSizeMismatch = false;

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
     * What the join form answers to a code that matches no team (D-CMP-60):
     * one short sentence that lists no reasons and names no team.
     */
    public static function joinRefusal(): string
    {
        return __('This code does not exist. Check the spelling.');
    }

    /**
     * The competition a join refusal is about, so the join form can name it;
     * null where the cause has none (a missing ticket, an unknown code).
     */
    public function joinCompetitionId(): ?string
    {
        return $this->joinCompetitionId;
    }

    /**
     * Lets the Action that knows the competition (`JoinTeamByCode`) put its
     * name on the refusal, so the controller never reads a model.
     */
    public function namingCompetition(?string $name): self
    {
        $this->joinCompetitionName = $name;

        return $this;
    }

    /**
     * The sentence for the join form once the code matched a team (D-CMP-60,
     * #776): the real reason, with the competition's name where there is one
     * (`namingCompetition()`), or `participantMessage()` for any other cause.
     */
    public function joinMessage(): string
    {
        $competition = $this->joinCompetitionName ?? __('this tournament');

        return match ($this->joinKind) {
            'roster_full' => __('This team is full: the team size in :competition is :size.', [
                'competition' => $competition,
                'size' => (string) $this->joinTeamSize,
            ]),
            'playing_elsewhere' => __('You already play for another team in :competition.', ['competition' => $competition]),
            'signup_closed' => __('Signup for :competition is closed.', ['competition' => $competition]),
            'no_ticket' => __('You need a ticket in your own name for this event.'),
            'already_on_team' => __('You are already on this team.'),
            default => $this->participantMessage(),
        };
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
        $exception = self::refusal(
            sprintf('Signup for competition [%s] is not open.', $competitionId),
            __('Signup for this tournament is not open.'),
        );
        $exception->joinKind = 'signup_closed';
        $exception->joinCompetitionId = $competitionId;

        return $exception;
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

    /**
     * #798, D-CMP-74: another entry of the competition already goes by this
     * name. Names are unique per competition, not per event; the sentence
     * offers a free variant.
     */
    public static function teamNameTaken(string $competitionId, string $teamId, string $name, string $suggestion): self
    {
        $sentence = self::teamNameTakenSentence($name, $suggestion);
        $exception = self::refusal(
            sprintf('Team [%s] cannot enter competition [%s]: another entry already uses the name "%s".', $teamId, $competitionId, $name),
            $sentence,
        );
        $exception->deskMessage = $sentence;

        return $exception;
    }

    /** The one sentence for a taken team name, in the console and on the player's page. */
    public static function teamNameTakenSentence(string $name, string $suggestion): string
    {
        return __('Another team in this tournament is already called ":name". Choose a different name, for example ":suggestion".', [
            'name' => $name,
            'suggestion' => $suggestion,
        ]);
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
        $exception->joinKind = 'no_ticket';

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
        $exception->joinKind = 'playing_elsewhere';
        $exception->joinCompetitionId = $competitionId;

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

    /**
     * #793, D-CMP-64: the desk adds an entry to a running Swiss stage only
     * while its "late entry until round N" allows it; `$reason` is the
     * sentence saying which rule stopped it (`SwissLateEntry::refusal()`).
     */
    public static function lateEntryRefused(string $competitionId, string $reason): self
    {
        $exception = new self(sprintf('Competition [%s] is running; a late entry is refused: %s', $competitionId, $reason));
        $exception->deskMessage = $reason;

        return $exception;
    }

    /**
     * #680: once any stage is drawn, the field is the bracket's; the desk
     * resets the draw first. A drawn Swiss stage has a second way (#797): late
     * entry, which the message names.
     */
    public static function bracketAlreadyDrawn(string $competitionId, bool $swiss = false): self
    {
        $exception = new self(sprintf(
            'Competition [%s] has a drawn bracket; no entry is added behind it (#680).',
            $competitionId,
        ));
        $exception->deskMessage = $swiss
            ? __('The bracket is already drawn, so no entry can be added. Reset the draw, or switch on "Late entry until round" on the Swiss stage.')
            : __('The bracket is already drawn, so no entry can be added. Reset the draw first.');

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
        $exception = self::refusal(
            sprintf('User [%s] is already on team [%s].', $userId, $teamId),
            __('You are already playing on a team in this tournament.'),
        );
        $exception->joinKind = 'already_on_team';

        return $exception;
    }

    public static function rosterFull(
        string $teamId,
        string $competitionId,
        int $teamSize,
        int $rosterSize,
    ): self {
        $exception = self::refusal(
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
        $exception->joinKind = 'roster_full';
        $exception->joinCompetitionId = $competitionId;
        $exception->joinTeamSize = $teamSize;

        return $exception;
    }

    /**
     * D-CMP-61 (#777): a team that holds a live slot in a competition of
     * another team size cannot enter this one. Its roster is bounded by the
     * smaller contest, so the entry would leave the captain unable to fill
     * the team, and nobody would say why until a teammate's join failed.
     * Both audiences are told which competition holds the team and to start a
     * new team instead. Names are the competitions' own, no ULIDs.
     */
    public static function teamSizeMismatch(
        string $teamId,
        string $competitionId,
        string $otherCompetitionName,
        int $otherTeamSize,
        int $teamSize,
    ): self {
        $exception = self::refusal(
            sprintf(
                'Team [%s] holds a slot in [%s] with team size %d, and competition [%s] has team size %d '
                .'(D-CMP-61); a team is entered only where the team size is the same.',
                $teamId,
                $otherCompetitionName,
                $otherTeamSize,
                $competitionId,
                $teamSize,
            ),
            __('Your team already plays in :competition with team size :size. Create a new team for this tournament.', [
                'competition' => $otherCompetitionName,
                'size' => (string) $otherTeamSize,
            ]),
        );
        $exception->deskMessage = __('This team already plays in :competition with team size :size, and this competition has team size :wanted. Create a new team for it.', [
            'competition' => $otherCompetitionName,
            'size' => (string) $otherTeamSize,
            'wanted' => (string) $teamSize,
        ]);
        $exception->teamSizeMismatch = true;

        return $exception;
    }

    /** True for the D-CMP-61 refusal, which the player page answers with a way to start a new team. */
    public function isTeamSizeMismatch(): bool
    {
        return $this->teamSizeMismatch;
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
