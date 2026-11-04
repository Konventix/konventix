<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;

/**
 * The console user running the Action, read while it runs: an audit event
 * announced after commit may fire once the dispatcher's actor is gone, so the
 * Action names the user itself. Null for a system actor or a direct call.
 */
trait NamesTheActingUser
{
    private function actingUserId(): ?string
    {
        $actor = app(ActorContext::class)->current();

        return $actor?->type === ActorType::User ? $actor->id : null;
    }
}
