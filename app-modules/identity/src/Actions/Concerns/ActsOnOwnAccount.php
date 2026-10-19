<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * The row half of ADR-0015 for a person's own account (step-5 R52): the
 * capability is `platform.authenticated`, so every signed-in person passes
 * it, and this rule then admits only the account holder — the first
 * argument (the account, or its id) must be the actor. A named system actor
 * always passes. An API token never does: it is not a person.
 */
trait ActsOnOwnAccount
{
    /**
     * @param  array<int|string, mixed>  $arguments  the account is the first argument
     */
    private function isOwnAccount(Actor $actor, array $arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $account = $arguments[0] ?? null;
        $accountId = $account instanceof Authenticatable
            ? (string) $account->getAuthIdentifier()
            : (is_string($account) ? $account : null);

        return $actor->type === ActorType::User && $accountId !== null && $accountId === $actor->id;
    }
}
