<?php

declare(strict_types=1);

namespace Konventix\Competition\Pages;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Competition\Data\BracketMatchData;
use Konventix\Competition\Data\BracketSideData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchResultReport;

/**
 * What a member of one side may do on a match right now (design §8.2, §8.4):
 * report, confirm, dispute. Two readers ask this: the match page's buttons
 * (`TournamentPages::matchViewer`) and the hub's nudge (`Hub\NextGamesCard`,
 * §10a). One rule for both, so the card never says "Ergebnis melden" on a
 * match whose page offers no form.
 *
 * The Actions refuse anything this lets through; this is the interface's
 * reading of the same rules, not a second guard.
 */
final readonly class MatchPowers
{
    public function __construct(
        public bool $canReport,
        public bool $canConfirm,
        public bool $canDispute,
        /** Every side is there: no slot waits on an undecided match, and it is not a bye. */
        public bool $everySide,
        public bool $canStart,
        /** A side may confirm the game server's pending result (spec A8); false once its side has. */
        public bool $canConfirmServer = false,
        /** A pending game-server result is the desk's to confirm (`desk_confirm`, `desk_only`, or past its window). */
        public bool $serverWithDesk = false,
    ) {}

    /**
     * The claims on a match that still count: those filed by an entrant who
     * stands in one of its slots now. A correction upstream, or a
     * disqualification, can move a side out of a slot after it reported,
     * and its claim is then nobody's to confirm or dispute — the rule the
     * Actions apply since the final review's wave A (part 4, I1). The match
     * page and the hub card read through here, so neither offers a confirm
     * the Action would refuse (fix wave B, item 11).
     *
     * @param  Collection<int, MatchResultReport>  $reports  the match's claims, in filing order
     * @return Collection<int, MatchResultReport>
     */
    public static function currentClaims(Collection $reports, BracketMatchData $data): Collection
    {
        $sides = array_values(array_filter(array_map(
            static fn (BracketSideData $side): ?string => $side->entrantId,
            $data->sides,
        )));

        return $reports
            ->filter(static fn (MatchResultReport $report): bool => in_array($report->entrant_id, $sides, true))
            ->values();
    }

    /**
     * @param  MatchResultReport|null  $own  the viewer's side's report
     * @param  MatchResultReport|null  $opposing  another side's report
     * @param  MatchResultReport|null  $server  the game server's pending report (spec A8)
     * @param  int|null  $viewerPosition  the viewer's slot, for whether its side confirmed the server already
     */
    public static function of(
        Competition $competition,
        CompetitionMatch $match,
        BracketMatchData $data,
        ?MatchResultReport $own,
        ?MatchResultReport $opposing,
        ?MatchResultReport $server = null,
        ?int $viewerPosition = null,
    ): self {
        $participants = $competition->result_submission_mode === ResultSubmissionMode::Participants;
        $competitionOver = in_array($competition->status, [CompetitionStatus::Finished, CompetitionStatus::Cancelled], true);
        $open = in_array($match->state, [MatchState::Pending, MatchState::Scheduled, MatchState::Live], true)
            && ! $competitionOver;
        // Every side is there: no slot waits on an undecided match. A bye has
        // nobody to report against, so it is the desk's to settle.
        $everySide = count(array_filter($data->sides, fn (BracketSideData $slot): bool => $slot->entrantId !== null)) >= 2
            && ! collect($data->sides)->contains(fn (BracketSideData $slot): bool => $slot->awaiting);

        $canStart = $everySide
            && in_array($match->state, [MatchState::Pending, MatchState::Scheduled], true)
            && ! $match->isDisputed()
            && in_array($competition->status, [CompetitionStatus::SignupClosed, CompetitionStatus::Running], true);

        // Spec A8: the sides confirm a game-server result only in
        // `sides_confirm` and only until it goes to the desk (fix round 1).
        $serverWithDesk = $server !== null
            && ($competition->gameServerResultModeInEffect() !== GameServerResultMode::SidesConfirm || $server->escalated_at !== null);
        $sides = [];

        foreach ($data->sides as $slot) {
            if ($slot->entrantId !== null) {
                $sides[$slot->position] = $slot->entrantId;
            }
        }

        return new self(
            canReport: $participants && $open && $everySide && ! $match->isDisputed(),
            // During a dispute the sides may still agree after all: the
            // server takes the confirm and closes the dispute (final review,
            // wave A, part 1 I5). So a side that disputed — with a claim of
            // its own or without — may confirm the other side's claim then.
            // Outside a dispute a side with a claim of its own never faces an
            // opposing one: a different claim made it a dispute, and an equal
            // one settled the match (fix wave B, item 12).
            canConfirm: $participants && $open && $opposing !== null
                && ($own === null || $match->isDisputed()),
            // A dispute is the one thing a side may still raise once a result
            // stands (§8.4) — against the other side's claim, or against the
            // recorded result. Never a second one while the desk has the first,
            // and never in `desk_only`: there the desk records and the sides
            // take their objection to the desk in person (§8.1). A side may
            // still confirm or dispute a pending game-server result (spec
            // A8) — the same participant rules as a claim.
            canDispute: $participants
                && ! $match->isDisputed()
                && $match->state !== MatchState::Cancelled
                && ! $competitionOver
                && ($opposing !== null || $server !== null || $match->state === MatchState::Finished),
            everySide: $everySide,
            canStart: $canStart,
            canConfirmServer: $participants && $open && $server !== null && ! $serverWithDesk && ! $match->isDisputed()
                && $viewerPosition !== null && ! in_array($viewerPosition, $server->confirmedPositions($sides), true),
            serverWithDesk: $serverWithDesk,
        );
    }
}
