<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Accounts\AfterMergeCommit;

/**
 * #285 (spec B8): the person's rows in tournaments move to the survivor —
 * team memberships (a solo entrant is a team of one, so this is also how a
 * person's entries move), interests, eligibility and check-in projections,
 * and what they typed in: score entries and result reports. The match
 * history's `actor_user_id` and the desk's `verified_by` / `rejected_by`
 * are actor columns and stay; `ProjectLinkedIdentity::handleAccountsMerged`
 * keeps moving the linked-identity projection.
 *
 * Same team on both accounts (`unique(competition_team_id, user_id)`): the
 * survivor's row stays and becomes captain when the closed account was —
 * a team keeps exactly one captain. Same interest
 * (`unique(competition_id, user_id)`): the survivor's row stays. The Board
 * of every event whose rosters changed is forgotten after the commit (not in a preview).
 * A survivor who ends up in two live entries of one tournament is reported
 * (#432); nothing is withdrawn on the organisers' behalf.
 */
final class MoveCompetitionDataOnAccountsMerged
{
    private const string MODULE = 'competition';

    private const string KEPT = "Kept the surviving account's entry; the closed account's duplicate was removed.";

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $teamIds = $this->moveTeamMembers($from, $to, $report);

        $sharedCompetitions = CompetitionInterest::withoutBrandScope()->where('user_id', $to)->pluck('competition_id')->all();
        $dropped = CompetitionInterest::withoutBrandScope()->where('user_id', $from)->whereIn('competition_id', $sharedCompetitions)->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, 'Interest in the same tournament', self::KEPT);
        }

        $report->record(self::MODULE, 'Tournament interests', CompetitionInterest::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));
        $report->record(self::MODULE, 'Tournament eligibility', EligibleRegistration::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));
        $report->record(self::MODULE, 'Tournament check-in presence', AdmissionPresence::withoutBrandScope()->where('holder_user_id', $from)->update(['holder_user_id' => $to]));
        AdmissionPresence::withoutBrandScope()->where('buyer_user_id', $from)->update(['buyer_user_id' => $to]);
        $this->moveEntryTickets($from, $to, $report);
        $report->record(self::MODULE, 'Submitted scores', ScoreEntry::withoutBrandScope()->where('submitted_by_user_id', $from)->update(['submitted_by_user_id' => $to]));
        $report->record(self::MODULE, 'Reported match results', MatchResultReport::withoutBrandScope()->where('reported_by_user_id', $from)->update(['reported_by_user_id' => $to]));

        if ($teamIds !== [] && ! $report->isDryRun()) {
            $eventIds = CompetitionTeam::withoutBrandScope()
                ->whereIn('id', $teamIds)
                ->distinct()
                ->pluck('event_id')
                ->all();

            // After the commit: a forget inside the transaction lets a board
            // request re-cache the pre-merge rosters before they move.
            AfterMergeCommit::run(static function () use ($eventIds): void {
                $board = app(BoardCache::class);

                foreach ($eventIds as $eventId) {
                    $board->forget($eventId);
                }
            });
        }
    }

    /**
     * Set-based: the memberships in a team the survivor is not in move with
     * one update; only the rare shared team is handled row by row (one
     * captaincy hand-over each). Afterwards a competition the survivor now
     * has two live entries in is reported — the rosters stay as they are and
     * an organiser decides which entry plays.
     *
     * @return list<string> the teams whose roster changed
     */
    private function moveTeamMembers(string $from, string $to, AccountMergeReport $report): array
    {
        $closedTeamIds = array_values(array_unique(array_map(
            strval(...),
            CompetitionTeamMember::withoutBrandScope()->where('user_id', $from)->pluck('competition_team_id')->all(),
        )));

        if ($closedTeamIds === []) {
            return [];
        }

        $sharedTeamIds = CompetitionTeamMember::withoutBrandScope()
            ->where('user_id', $to)
            ->whereIn('competition_team_id', $closedTeamIds)
            ->pluck('competition_team_id')
            ->map(strval(...))
            ->all();

        foreach (CompetitionTeamMember::withoutBrandScope()->where('user_id', $from)->whereIn('competition_team_id', $sharedTeamIds)->get() as $closed) {
            if ($closed->role === TeamRole::Captain) {
                CompetitionTeamMember::withoutBrandScope()
                    ->where('competition_team_id', $closed->competition_team_id)
                    ->where('user_id', $to)
                    ->update(['role' => TeamRole::Captain]);
            }

            $closed->delete();

            $report->conflict(self::MODULE, 'Membership in the same team', "Kept the surviving account's membership; the captaincy stays with the person.");
        }

        $report->record(self::MODULE, 'Team memberships', CompetitionTeamMember::withoutBrandScope()
            ->where('user_id', $from)
            ->update(['user_id' => $to]));

        $this->reportDoubleEntries($closedTeamIds, $to, $report);

        return $closedTeamIds;
    }

    /**
     * The tickets the closed account's entries stand on (D-CMP-39) go with
     * its memberships. Where the survivor already stands on an entry of the
     * same competition, the survivor's row is kept (one per person and
     * competition, D-CMP-48) and the closed account's goes: its lock stays
     * with the admission (Admission moves the holder, ADR-0085) and is
     * released with that entry or the competition, both of which release
     * every lock of an entrant at once.
     */
    private function moveEntryTickets(string $from, string $to, AccountMergeReport $report): void
    {
        $survivorsCompetitions = EntryTicket::withoutBrandScope()->where('user_id', $to)->pluck('competition_id')->all();

        EntryTicket::withoutBrandScope()
            ->where('user_id', $from)
            ->whereIn('competition_id', $survivorsCompetitions)
            ->delete();

        $report->record(self::MODULE, 'Tournament ticket locks', EntryTicket::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));
    }

    /**
     * One conflict line per competition in which the survivor now plays for
     * two teams, counted over the teams the merge touched.
     *
     * @param  list<string>  $touchedTeamIds
     */
    private function reportDoubleEntries(array $touchedTeamIds, string $to, AccountMergeReport $report): void
    {
        $competitions = Entrant::withoutBrandScope()
            ->whereIn('competition_team_id', $touchedTeamIds)
            ->whereNotIn('state', [EntrantState::Withdrawn->value, EntrantState::Disqualified->value])
            ->pluck('competition_id');

        $double = Entrant::withoutBrandScope()
            ->whereIn('competition_id', $competitions)
            ->whereNotIn('state', [EntrantState::Withdrawn->value, EntrantState::Disqualified->value])
            ->whereIn('competition_team_id', CompetitionTeamMember::withoutBrandScope()->where('user_id', $to)->select('competition_team_id'))
            ->selectRaw('competition_id')
            ->groupBy('competition_id')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($double as $unused) {
            $report->conflict(self::MODULE, 'Two teams in the same tournament', 'Both entries were kept; an organiser decides which one plays.');
        }
    }
}
