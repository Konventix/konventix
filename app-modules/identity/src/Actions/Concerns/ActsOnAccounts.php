<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Concerns\ScopesAccounts;
use Konventix\Identity\Enums\AccountState;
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

    /**
     * Whether the account is still a live one: a merged or anonymized account
     * has nothing left to edit or secure (#800).
     */
    private function openAccount(User $user): bool
    {
        return ! in_array($user->state, [AccountState::Anonymized, AccountState::Merged], true);
    }

    private function accountInScope(User $user, ConsoleScope $scope): bool
    {
        return $this->whereAccountInScope(User::query()->whereKey($user->getKey()), $scope)->exists();
    }

    /**
     * Whether an API token may change the sign-in address of, lock or unlock
     * `$user` (#742). A new address plus "verified" is the first step of taking
     * an account over (a password reset goes to it), and a lock takes a person
     * out of the whole instance, so a token may only do either to an
     * account whose every capability, over every role it holds on any team,
     * the token holds itself - the rule of `GuardsRoleWrites::guardRoleHeld`
     * (#734) turned around: a token that manages users but is weaker than an
     * administrator must not be able to become that administrator. A
     * closed account (merged, anonymized) is refused to a token too.
     * #747: a person in the console is held to the same rule (the capability
     * and the row rule are not enough: someone with `ManageUsers` but fewer
     * rights could otherwise point an administrator's address at a mailbox
     * they read and reset the password). The system (the bounce listener)
     * is not constrained. The old address hears about a change either way (#748).
     */
    private function tokenMayActOnAccount(Actor $actor, User $user): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        if ($actor->type === ActorType::ApiToken
            && in_array($user->state, [AccountState::Anonymized, AccountState::Merged], true)) {
            return false;
        }

        $roles = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $rolePermissions = (string) config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $permissions = (string) config('permission.table_names.permissions', 'permissions');

        $held = DB::table("{$roles} as mhr")
            ->join("{$rolePermissions} as rhp", 'rhp.role_id', '=', 'mhr.role_id')
            ->join("{$permissions} as p", 'p.id', '=', 'rhp.permission_id')
            ->where('mhr.model_type', $user->getMorphClass())
            ->where('mhr.model_id', $user->getKey())
            ->distinct()
            ->pluck('p.name')
            ->map(strval(...));

        // A permission given straight to the account (A2) is as strong as one a role carries.
        $direct = DB::table((string) config('permission.table_names.model_has_permissions', 'model_has_permissions').' as mhp')
            ->join("{$permissions} as dp", 'dp.id', '=', 'mhp.permission_id')
            ->where('mhp.model_type', $user->getMorphClass())
            ->where('mhp.model_id', $user->getKey())
            ->distinct()
            ->pluck('dp.name')
            ->map(strval(...));

        return $held->merge($direct)->every(fn (string $name): bool => $actor->can($name));
    }
}
