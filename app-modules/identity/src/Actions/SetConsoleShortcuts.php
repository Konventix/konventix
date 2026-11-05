<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Data\AccountPreferencesData;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Switches the operator console's plain-key shortcuts on or off for the
 * account holder (D-SRC-13, #677). Saved per account in
 * `AccountPreferencesData`; the other preferences are carried over untouched.
 */
final class SetConsoleShortcuts implements AuthorizesRows, AuthorizingAction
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

    public function handle(User $user, bool $enabled): User
    {
        $user->preferences = new AccountPreferencesData(
            emailNotifications: $user->preferences->emailNotifications,
            consoleShortcuts: $enabled,
        );
        $user->save();

        return $user;
    }
}
