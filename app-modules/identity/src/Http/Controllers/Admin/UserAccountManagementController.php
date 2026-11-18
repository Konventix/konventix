<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Identity\Actions\MarkUserEmailVerified;
use Konventix\Identity\Actions\RemoveUserPasskey;
use Konventix\Identity\Actions\ResendUserVerification;
use Konventix\Identity\Actions\ResetUserTwoFactor;
use Konventix\Identity\Actions\RevokeAllUserSessions;
use Konventix\Identity\Actions\SendUserPasswordReset;
use Konventix\Identity\Actions\UnlinkUserSocialAccount;
use Konventix\Identity\Actions\UpdateUserProfileFields;
use Konventix\Identity\Data\AdminUpdateUserProfileData;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The account page's operations on one person (#800): profile fields,
 * verification, password-reset link, two-factor, passkeys, linked accounts and
 * sessions. Each is an authorizing Action with its own capability and audit
 * entry (ADR-0015); this controller finds the account through the console's
 * reach (an account out of it does not exist, 404), dispatches and answers
 * with a toast. Locking, unlocking, the address, the undeliverable mark, the
 * merge and the console sign-in identity stay on `UserAdminController` and
 * `ConsoleOidcIdentityAdminController`.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class UserAccountManagementController
{
    public function updateProfile(User $user, AdminUpdateUserProfileData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UpdateUserProfileFields::class, $this->account($dispatcher, $user), $data);

        return $this->done(__('Profile saved.'), $user);
    }

    public function resendVerification(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(ResendUserVerification::class, $this->account($dispatcher, $user));

        return $this->done(__('Confirmation link sent.'), $user);
    }

    public function markVerified(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $marked = $dispatcher->dispatch(MarkUserEmailVerified::class, $this->account($dispatcher, $user));

        return $marked === true
            ? $this->done(__('Address marked as verified.'), $user)
            : $this->done(__('The address is already verified, or cannot be verified.'), $user, 'info');
    }

    public function sendPasswordReset(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(SendUserPasswordReset::class, $this->account($dispatcher, $user));

        return $this->done(__('Password reset link sent.'), $user);
    }

    public function resetTwoFactor(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $removed = $dispatcher->dispatch(ResetUserTwoFactor::class, $this->account($dispatcher, $user));

        return $removed === true
            ? $this->done(__('Two-factor authentication reset.'), $user)
            : $this->done(__('This account has no two-factor authentication to reset.'), $user, 'info');
    }

    public function removePasskey(User $user, string $credential, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        // Another account's passkey does not exist here (404).
        $dispatcher->dispatch(RemoveUserPasskey::class, $account, $account->passkeys()->whereKey($credential)->firstOrFail());

        return $this->done(__('Passkey removed.'), $user);
    }

    public function unlinkSocialAccount(User $user, string $identity, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        /** @var SocialIdentity $found */
        $found = $account->socialIdentities()->whereKey($identity)->firstOrFail();

        $dispatcher->dispatch(UnlinkUserSocialAccount::class, $account, $found);

        return $this->done(__('Linked account removed.'), $user);
    }

    public function revokeSessions(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $ended = $dispatcher->dispatch(RevokeAllUserSessions::class, $this->account($dispatcher, $user));

        return $this->done(trans_choice(':count session ended.|:count sessions ended.', (int) $ended, ['count' => (int) $ended]), $user);
    }

    private function done(string $message, User $user, string $type = 'success'): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('admin.users.edit', $user);
    }

    /** The route-bound account, re-found through the console's reach: out of it, it does not exist (404). */
    private function account(ActionDispatcher $dispatcher, User $user): User
    {
        return $dispatcher->query(AccountsInScopeQuery::class)->whereKey($user->getKey())->firstOrFail();
    }
}
