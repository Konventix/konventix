<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Permissions\PermissionHolders;

/**
 * The R8 rule for changing a ticket holder, once (ADR-0015 step 2): the
 * buyer by ownership, or an operator holding the given permission for the
 * admission's brand, checked through Platform's `PermissionHolders` so this
 * module imports no User model (ADR-0004). Used by `AssignHolder` (with
 * `Permission::AssignHolder`) and `UnassignHolder` (with
 * `Permission::ReassignHolder`); the using class defines `ACTOR_MANAGER`
 * and `ACTOR_OPERATOR`.
 */
trait AuthorizesHolderChange
{
    /**
     * The guard half: system actors pass, a person must be the actor the
     * call names and must be allowed to change the holder.
     */
    private function mayChangeHolder(Actor $actor, mixed $admission, mixed $actorType, mixed $actorUserId, Permission $permission): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        return $actor->type === ActorType::User
            && is_string($actorUserId)
            && $actorUserId === $actor->id
            && $admission instanceof Admission
            && is_string($actorType)
            && $this->holderChangeRefusal($admission, $actorType, $actorUserId, $permission) === null;
    }

    /**
     * Null when allowed, else why not.
     */
    private function holderChangeRefusal(Admission $admission, string $actorType, ?string $actorUserId, Permission $permission): ?string
    {
        if ($actorType === self::ACTOR_MANAGER) {
            return $actorUserId !== null && $admission->buyer_user_id === $actorUserId
                ? null
                : 'This ticket belongs to another registration.';
        }

        if ($actorType === self::ACTOR_OPERATOR) {
            $holders = $actorUserId === null
                ? []
                : app(PermissionHolders::class)->userIdsWithPermission($admission->brand_id, $permission->value);

            return $actorUserId !== null && in_array($actorUserId, $holders, true)
                ? null
                : sprintf('Changing a holder at the desk needs %s.', $permission->value);
        }

        return "Unknown actor type [{$actorType}].";
    }
}
