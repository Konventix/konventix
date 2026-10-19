<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\ConsoleOidcIdentityUnlinked;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * "Verbindung lösen" on the console user page (#534, spec §4): removes the
 * account's `oidc` identity row and nothing else (R10) — the roles stay
 * until the next single sign-on, which links again by a confirmed address
 * or is refused. No last-way-in guard: an operator may always remove it,
 * and the account keeps whatever else it has. Row authorisation is the
 * console scope's (`ActsOnAccounts`).
 */
final class UnlinkConsoleOidcIdentity implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::ManageConsoleSso;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnAccounts($actor, $arguments);
    }

    /**
     * @return bool whether there was a connection to remove
     */
    public function handle(User $user): bool
    {
        return DB::transaction(function () use ($user): bool {
            $removed = $user->socialIdentities()->where('provider', OidcIdentity::PROVIDER)->delete();

            if ($removed === 0) {
                return false;
            }

            AfterCommit::dispatch(new ConsoleOidcIdentityUnlinked(
                userId: (string) $user->getKey(),
                actorUserId: $this->actingUserId(),
            ));

            return true;
        });
    }
}
