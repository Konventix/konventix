<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An organizer puts somebody on a team by user search (design §5.2,
 * `ManageEntrants`) — the desk's version of the invite code, for the player
 * standing in front of them whose captain has already gone to get food.
 *
 * Every rule the self-service join obeys still applies: the §5.1 gate, the
 * roster bound, the interested-list retirement and the completeness
 * recompute, all of them in `MaintainsTeamRoster`. An organizer power is a
 * shortcut past the *code*, not past the eligibility.
 *
 * Reached through the dispatcher (ADR-0015 step 4); the capability and the console row rule are `capability()` and `authorize()`.
 */
final class AddTeamMember implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use MaintainsTeamRoster;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntrants;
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

    public function handle(CompetitionTeam $team, string $userId): CompetitionTeamMember
    {
        return DB::transaction(fn (): CompetitionTeamMember => $this->addRosterMember($team, $userId));
    }
}
