<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Events\UserCredentialsChanged;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Sets or changes the account holder's password (`settings/password`,
 * step-5 R52). The current-password check and the strength rules are the
 * request's (`PasswordUpdateData`); the model's `hashed` cast hashes it.
 */
final class UpdateOwnPassword implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isOwnAccount($actor, $arguments);
    }

    public function handle(User $user, string $password): void
    {
        DB::transaction(fn () => $user->update(['password' => $password]));

        event(new UserCredentialsChanged((string) $user->getKey(), UserCredentialsChanged::PASSWORD_CHANGED, now()->toIso8601String()));
    }
}
