<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * The row half of ADR-0015 for comments, reactions and reports (step-5
 * R59): the person the operation names must be the actor — nobody comments,
 * reacts or reports in somebody else's name. The subject's own read and write
 * rules stay where they are (`Subjects::resolve()`, `Subject::canInteract()`
 * inside the Action). System actors pass (seeders, moderation tooling).
 */
trait ActsAsTheParticipant
{
    private function isTheParticipant(Actor $actor, mixed $person): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        return $actor->type === ActorType::User
            && $person instanceof Authenticatable
            && (string) $person->getAuthIdentifier() === $actor->id;
    }
}
