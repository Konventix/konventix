<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\UserAccountLocked;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Locks an account: `AuthenticateUser` refuses locked accounts at login,
 * so the lock takes effect at the next authentication attempt. Idempotent —
 * locking a locked account changes nothing and emits nothing.
 */
final class LockUserAccount implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::LockUser;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnAccounts($actor, $arguments);
    }

    public function handle(User $user, string $reasonCode): User
    {
        return DB::transaction(function () use ($user, $reasonCode): User {
            if ($user->state === AccountState::Locked) {
                return $user;
            }

            $user->forceFill(['state' => AccountState::Locked])->save();

            event(new UserAccountLocked(
                userId: $user->id,
                reasonCode: $reasonCode,
                lockedAt: now()->toIso8601String(),
            ));

            return $user;
        });
    }
}
