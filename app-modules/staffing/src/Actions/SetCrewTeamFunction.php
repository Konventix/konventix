<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\Team;

/**
 * Puts a crew member in a team, or changes what they do there: one cell of the
 * crew matrix (#661, D-CRW-04).
 *
 * The function is free text, trimmed, at most 60 characters, empty meaning "no
 * function stated". "Leitung", "Vertreter" and "Mitglied" are only what the
 * console suggests; nothing reads the text for a decision and it grants no
 * right. A cell edited by hand is the lead's own from then on: ending the
 * shift that created it no longer takes it away.
 *
 * Both rows must belong to the same event, or the team is `TeamGone` (a team
 * deleted meanwhile reads the same). Idempotent per person and team.
 *
 * @throws TeamGone
 */
final class SetCrewTeamFunction implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    /** The longest function text (D-CRW-04). */
    public const int FUNCTION_MAX = 60;

    public static function capability(): BackedEnum
    {
        return Permission::ManageAssignments;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(CrewMember $member, Team $team, ?string $function, ?string $actorUserId = null): CrewTeamMembership
    {
        $function = $function === null ? null : mb_substr(trim($function), 0, self::FUNCTION_MAX);
        $function = $function === '' ? null : $function;

        return DB::transaction(function () use ($member, $team, $function, $actorUserId): CrewTeamMembership {
            // Shared lock, like a shift move: `DeleteTeam` takes the team
            // exclusively, so this waits for it and then finds the team gone.
            $liveTeam = Team::withoutBrandScope()
                ->where('brand_id', $member->brand_id)
                ->where('event_id', $member->event_id)
                ->whereKey($team->id)
                ->sharedLock()
                ->first() ?? throw TeamGone::for($team->id);

            $cell = CrewTeamMembership::withoutBrandScope()
                ->where('crew_member_id', $member->id)
                ->where('team_id', $liveTeam->id)
                ->lockForUpdate()
                ->first() ?? new CrewTeamMembership(['crew_member_id' => $member->id, 'team_id' => $liveTeam->id]);

            $cell->forceFill(['brand_id' => $member->brand_id, 'function' => $function, 'from_shift' => false])->save();

            $this->forgetCrewSection($member->brand_id, $member->event_id);

            $this->announce(new RosterActionRecorded(
                action: 'staffing.crew-team-set',
                subjectId: $member->id,
                brandId: $member->brand_id,
                actorUserId: $actorUserId,
                context: ['event_id' => $member->event_id, 'user_id' => $member->user_id, 'team_id' => $liveTeam->id, 'function' => $function],
            ));

            return $cell;
        });
    }
}
