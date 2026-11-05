<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\TeamNameTaken;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Team;

/**
 * Creates a team at an event. The brand comes from the event's read model,
 * never from ambient context (ADR-0010).
 *
 * The insert runs in its own transaction: a clash with the unique team name
 * (`teams_brand_id_event_id_name_unique`) then rolls back to a savepoint when
 * a caller already holds a transaction (a dry run does), and surfaces as
 * `TeamNameTaken`, which every caller can turn into a field error.
 *
 * The `staffing.team-created` audit entry follows the commit and names the
 * ambient actor (a person or an API token).
 *
 * @throws TeamNameTaken
 */
final class CreateTeam implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageTeams;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(EventSummary $event, string $name, ?string $area, bool $requiresApproval): Team
    {
        try {
            return DB::transaction(function () use ($event, $name, $area, $requiresApproval): Team {
                $team = new Team([
                    'event_id' => $event->event_id,
                    'name' => $name,
                    'area' => $area,
                    'requires_approval' => $requiresApproval,
                ]);
                $team->forceFill(['brand_id' => $event->brand_id])->save();

                $this->announce(new RosterActionRecorded(
                    action: 'staffing.team-created',
                    subjectId: $team->id,
                    brandId: $team->brand_id,
                    actorUserId: null,
                    context: ['event_id' => $event->event_id, 'name' => $name],
                ));

                return $team;
            });
        } catch (QueryException $e) {
            throw str_contains($e->getMessage(), TeamNameTaken::CONSTRAINT) ? TeamNameTaken::onEvent($event->event_id, $name) : $e;
        }
    }
}
