<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\EligibleRegistration;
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
     * @return list<string> the teams whose roster changed
     */
    private function moveTeamMembers(string $from, string $to, AccountMergeReport $report): array
    {
        $closedRows = CompetitionTeamMember::withoutBrandScope()->where('user_id', $from)->get();

        $survivorRows = CompetitionTeamMember::withoutBrandScope()
            ->where('user_id', $to)
            ->whereIn('competition_team_id', $closedRows->pluck('competition_team_id'))
            ->get()
            ->keyBy('competition_team_id');

        $moved = 0;

        foreach ($closedRows as $closed) {
            $kept = $survivorRows->get($closed->competition_team_id);

            if ($kept === null) {
                $closed->forceFill(['user_id' => $to])->save();
                $moved++;

                continue;
            }

            if ($closed->role === TeamRole::Captain && $kept->role !== TeamRole::Captain) {
                $kept->forceFill(['role' => TeamRole::Captain])->save();
            }

            $closed->delete();

            $report->conflict(self::MODULE, 'Membership in the same team', "Kept the surviving account's membership; the captaincy stays with the person.");
        }

        $report->record(self::MODULE, 'Team memberships', $moved);

        return array_values(array_unique(array_map(strval(...), $closedRows->pluck('competition_team_id')->all())));
    }
}
