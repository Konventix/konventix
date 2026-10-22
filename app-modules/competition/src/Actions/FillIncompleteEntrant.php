<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * One of the two answers to §5.4's prompt: the organizer fills a short roster
 * up from the interested list (or from any eligible person) and the entry
 * becomes `registered`.
 *
 * This is the reason the interested list exists and the reason an incomplete
 * entrant holds a slot: three players who put their name down for a 5v5 and
 * two more who wrote "would play, no team" are a team, and the only thing
 * missing was somebody to introduce them.
 *
 * The chosen people are notified through Messaging, because being put on a
 * stranger's roster is news you should not discover at the desk.
 *
 * The state is **not** written here. Each added member goes through
 * `MaintainsTeamRoster`, which calls `SyncEntrantCompleteness`; when the
 * roster reaches the discipline's `team_size` the entry moves to `registered`
 * by itself. One place decides what "complete" means, and it is not this
 * Action.
 *
 * No second `EntrantRegistered`. The entry was announced when it was made —
 * with `state: incomplete` — and announcing it again under the same entrant
 * id would have consumers registering one team twice. The roster's final
 * shape reaches GameOps where it is actually needed, on `MatchScheduled`.
 *
 * Reached through the dispatcher (ADR-0015 step 4); the capability and the console row rule are `capability()` and `authorize()`.
 */
final class FillIncompleteEntrant implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use MaintainsTeamRoster;
    use NotifiesRosterMembers;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntrants;
    }

    /**
     * The people picked are told by this Action's own notice below, once; a
     * second "team complete" mail for the same moment would only repeat it.
     */
    protected function announcesCompletion(): bool
    {
        return false;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  list<string>  $userIds  the people the organizer picked, in order
     */
    public function handle(Entrant $entrant, array $userIds): Entrant
    {
        return DB::transaction(function () use ($entrant, $userIds): Entrant {
            if ($entrant->state !== EntrantState::Incomplete) {
                throw CompetitionEntryException::entrantNotIncomplete((string) $entrant->getKey());
            }

            /** @var Competition $competition */
            $competition = Competition::withoutBrandScope()->whereKey($entrant->competition_id)->firstOrFail();

            /** @var CompetitionTeam $team */
            $team = CompetitionTeam::withoutBrandScope()->whereKey($entrant->competition_team_id)->firstOrFail();

            foreach ($userIds as $userId) {
                $this->addRosterMember($team, $userId);

                // The person joined a roster, so they are no longer looking.
                // `addRosterMember()` already retires interest for every
                // competition the team holds a slot in, this one included.
            }

            // After the commit and only where the brand has the module on,
            // like every other roster notice (final review, part 1).
            $this->notifyRosterAfterCommit(
                $userIds,
                $competition->brand_id,
                'competition.roster-filled',
                new EntrantNoticeData(
                    competitionName: $competition->name,
                    teamName: $team->name,
                    detail: 'The organizers added you to the team for this tournament.',
                    url: $this->competitionUrl($competition->brand_id, $competition),
                ),
            );

            return $entrant->refresh();
        });
    }
}
