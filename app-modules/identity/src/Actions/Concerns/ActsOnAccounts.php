<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Concerns;

use Illuminate\Support\Facades\Auth;
use Konventix\Identity\Concerns\ScopesAccounts;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Identity's accounts (#529): after the
 * dispatcher has checked the capability, a person may act only on an account
 * their **resolved** console scope reaches - the SQL
 * constraint of `Concerns\ScopesAccounts` (step-5 R54, #370). A system
 * actor always passes: the bounce listener is greppable by its name.
 */
trait ActsOnAccounts
{
    use ScopesAccounts;

    /**
     * @param  array<int|string, mixed>  $arguments  the account is the first argument
     */
    private function mayActOnAccounts(Actor $actor, array $arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $user = $arguments[0] ?? null;
        $scope = app(ConsoleScope::class);

        return $user instanceof User && $scope->isResolved() && $this->accountInScope($user, $scope);
    }

    /**
     * The person on whose behalf the running Action acts, for the contract
     * event's `actorUserId`: a user actor, otherwise none (the system, an API
     * token - the audit trail's ambient actor names those). An Action called
     * plainly from a controller (`UpdateUserAccount`) runs under no
     * `ActorContext`, so the authenticated user stands in; a dispatched system
     * actor always has a context and therefore still yields none.
     */
    private function actingUserId(): ?string
    {
        $actor = app(ActorContext::class)->current();

        if ($actor !== null) {
            return $actor->type === ActorType::User ? $actor->id : null;
        }

        $id = Auth::id();

        return $id === null ? null : (string) $id;
    }

    private function accountInScope(User $user, ConsoleScope $scope): bool
    {
        return $this->whereAccountInScope(User::query()->whereKey($user->getKey()), $scope)->exists();
    }
}
