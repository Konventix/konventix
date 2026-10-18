<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Assignment;

/**
 * A staffer gives their own shift back (D-STF-01). It replaces
 * `AssignmentPolicy::giveBack`: the capability is `claim-own-shifts`, and
 * `authorize()` asks that the actor *is* the holder of the row, in a console
 * scope that allows the row's brand with Staffing on. A lead who holds
 * every capability but not this row is refused; so is the system actor,
 * because giving back is by definition the holder's own act.
 *
 * The release itself is `ReleaseAssignment`'s (an Action calling an Action),
 * with the holder as the audit actor.
 */
final class GiveBackShift implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly ReleaseAssignment $release) {}

    public static function capability(): BackedEnum
    {
        return Permission::ClaimOwnShifts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $assignment = $arguments[0] ?? $arguments['assignment'] ?? null;

        return $assignment instanceof Assignment
            && $actor->type === ActorType::User
            && $actor->id === (string) $assignment->user_id
            && $this->mayActOnRows($actor, $assignment);
    }

    public function handle(Assignment $assignment): Assignment
    {
        return $this->release->handle($assignment, 'released', (string) $assignment->user_id);
    }
}
