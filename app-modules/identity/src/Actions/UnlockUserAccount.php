<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\AccountActionRecorded;
use Konventix\Identity\Events\UserAccountUnlocked;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Lifts an account lock. Idempotent — unlocking an active account changes
 * nothing and emits nothing.
 */
final class UnlockUserAccount implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::UnlockUser;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $this->mayActOnAccounts($actor, $arguments)
            && $user instanceof User
            && $this->tokenMayActOnAccount($actor, $user);
    }

    public function handle(User $user): User
    {
        return DB::transaction(function () use ($user): User {
            if ($user->state !== AccountState::Locked) {
                return $user;
            }

            $user->forceFill(['state' => AccountState::Active])->save();

            event(new UserAccountUnlocked(
                userId: $user->id,
                unlockedAt: now()->toIso8601String(),
            ));

            AfterCommit::dispatch(new AccountActionRecorded('identity.account.unlocked', (string) $user->id));

            return $user;
        });
    }
}
