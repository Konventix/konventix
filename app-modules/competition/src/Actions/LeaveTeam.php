<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * A player takes themselves off a roster (design §5.2, §10's `/my/tournaments`).
 *
 * Captaincy rotates to the longest-standing remaining member if the person
 * leaving held it — LanCore's rule, kept, because a team whose captain walked
 * off and left nobody able to regenerate the code or withdraw is a support
 * ticket every single time.
 *
 * Leaving may make an entry `incomplete`; that happens by itself in
 * `SyncEntrantCompleteness`, which is what the roster concern calls. The
 * entry is **not** withdrawn: four of five players still wanting to play is
 * exactly the case §5.4's fill-up exists for, and dropping them because one
 * person left would be the platform making the organizer's decision.
 *
 * ADR-0015 step 4 (R23): `platform.authenticated`; `authorize()` holds §11's
 * rule. Business refusals stay in `handle()` with their German sentences.
 */
final class LeaveTeam implements AuthorizesRows, AuthorizingAction
{
    use ChecksParticipant;
    use MaintainsTeamRoster;
    use ReadsArguments;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /** R23: a member takes only themselves off the roster. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $team = $this->argument($arguments, 0, 'team');

        return $team instanceof CompetitionTeam
            && $this->onRequestBrand($team->brand_id)
            && $this->actsAsThemselves($actor, $this->argument($arguments, 1, 'userId'))
            && $this->onTeam($actor, $team);
    }

    public function handle(CompetitionTeam $team, string $userId): void
    {
        DB::transaction(function () use ($team, $userId): void {
            $this->removeRosterMember($team, $userId);
        });
    }
}
