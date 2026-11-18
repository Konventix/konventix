<?php

declare(strict_types=1);

namespace Konventix\Identity\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Identity's capability catalog (ADR-0013). Acting on one's own account is a
 * policy question, not a capability — these govern administering OTHER
 * people's accounts.
 */
#[TypeScript]
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case ViewUsers = 'identity.view-users';
    case ManageUsers = 'identity.manage-users';
    case LockUser = 'identity.lock-user';
    case UnlockUser = 'identity.unlock-user';
    case ManageSocialProviders = 'identity.manage-social-providers';
    case ManageConsoleSso = 'identity.manage-console-sso';

    // #800: the account page's own operations, each its own capability so a
    // role can hold the one without the rest. All operator-only, like
    // `ManageUsers`: accounts are operator-global (ADR-0016).
    case EditUserProfile = 'identity.edit-user-profile';
    case ResendUserVerification = 'identity.resend-user-verification';
    case VerifyUserEmail = 'identity.verify-user-email';
    case SendUserPasswordReset = 'identity.send-user-password-reset';
    case ResetUserTwoFactor = 'identity.reset-user-two-factor';
    case RemoveUserPasskey = 'identity.remove-user-passkey';
    case UnlinkUserSocialAccount = 'identity.unlink-user-social-account';
    case RevokeUserSessions = 'identity.revoke-user-sessions';

    /**
     * Cases only the operator may hold (#163, D-CON-05): never in a brand
     * default role, refused on any brand-scoped role.
     */
    public static function operatorOnly(): array
    {
        return [
            self::ManageUsers, self::LockUser, self::UnlockUser,
            self::ManageSocialProviders, self::ManageConsoleSso,
            self::EditUserProfile, self::ResendUserVerification, self::VerifyUserEmail,
            self::SendUserPasswordReset, self::ResetUserTwoFactor, self::RemoveUserPasskey,
            self::UnlinkUserSocialAccount, self::RevokeUserSessions,
        ];
    }
}
