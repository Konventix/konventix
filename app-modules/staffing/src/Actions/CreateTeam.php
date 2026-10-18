<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Team;

/**
 * Creates a team at an event. The brand comes from the event's read model,
 * never from ambient context (ADR-0010).
 *
 * The insert runs in its own transaction: a clash with the unique team name
 * (`teams_brand_id_event_id_name_unique`) then rolls back to a savepoint when
 * a caller already holds a transaction, and the controller can turn the
 * `QueryException` into a field error.
 */
final class CreateTeam implements AuthorizesRows, AuthorizingAction
{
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
        return DB::transaction(function () use ($event, $name, $area, $requiresApproval): Team {
            $team = new Team([
                'event_id' => $event->event_id,
                'name' => $name,
                'area' => $area,
                'requires_approval' => $requiresApproval,
            ]);
            $team->forceFill(['brand_id' => $event->brand_id])->save();

            return $team;
        });
    }
}
