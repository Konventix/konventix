<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Actions\MarkUserEmailVerified;
use Konventix\Identity\Actions\RemoveUserPasskey;
use Konventix\Identity\Actions\ResendUserVerification;
use Konventix\Identity\Actions\ResetUserTwoFactor;
use Konventix\Identity\Actions\RevokeAllUserSessions;
use Konventix\Identity\Actions\SendUserPasswordReset;
use Konventix\Identity\Actions\UnlinkUserSocialAccount;
use Konventix\Identity\Actions\UpdateUserProfileFields;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Which of the account page's operations the viewer may run on this account
 * (#800), asked of the dispatcher so the page shows exactly the buttons whose
 * Action would not be refused: the capability and the account's reach.
 */
#[TypeScript]
final class UserAccountAbilitiesData extends Data
{
    public function __construct(
        public readonly bool $editProfile,
        public readonly bool $resendVerification,
        public readonly bool $markVerified,
        public readonly bool $sendPasswordReset,
        public readonly bool $resetTwoFactor,
        public readonly bool $removePasskey,
        public readonly bool $unlinkSocialAccount,
        public readonly bool $revokeSessions,
    ) {}

    public static function of(ActionDispatcher $dispatcher, User $account): self
    {
        return new self(
            $dispatcher->can(UpdateUserProfileFields::class, $account),
            $dispatcher->can(ResendUserVerification::class, $account),
            $dispatcher->can(MarkUserEmailVerified::class, $account),
            $dispatcher->can(SendUserPasswordReset::class, $account),
            $dispatcher->can(ResetUserTwoFactor::class, $account),
            $dispatcher->can(RemoveUserPasskey::class, $account),
            $dispatcher->can(UnlinkUserSocialAccount::class, $account),
            $dispatcher->can(RevokeAllUserSessions::class, $account),
        );
    }
}
