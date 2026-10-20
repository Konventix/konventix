<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\UserAccountUnlocked;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Lifts an account lock. Idempotent — unlocking an active account changes
 * nothing and emits nothing.
 */
final class UnlockUserAccount implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::UnlockUser;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnAccounts($actor, $arguments);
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

            return $user;
        });
    }
}
