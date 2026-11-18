<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\AccountActionRecorded;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Unlinks a social account (Steam, Discord) from an account on the console
 * (#800), through the owner's `UnlinkSocialIdentity` so the last-way-in guard
 * and the `SocialIdentityUnlinked` announcement are the same ones: an account
 * with no password and no other provider is refused, because the person could
 * never sign in again. The console's single sign-on identity is not handled
 * here (`UnlinkConsoleOidcIdentity`). Removing a way in keeps the reach rule of
 * an address change (`ActsOnAccounts::tokenMayActOnAccount`). Audited
 * (`identity.account.social-account-unlinked`, the provider).
 */
final class UnlinkUserSocialAccount implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public function __construct(private readonly UnlinkSocialIdentity $unlink) {}

    public static function capability(): BackedEnum
    {
        return Permission::UnlinkUserSocialAccount;
    }

    /** With no identity given (the page asking "may I at all?") only the account is judged. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;
        $identity = $arguments[1] ?? null;

        return $this->mayActOnAccounts($actor, $arguments)
            && $user instanceof User
            && $this->openAccount($user)
            && $this->tokenMayActOnAccount($actor, $user)
            && ($identity === null || ($identity instanceof SocialIdentity
                && (string) $identity->user_id === (string) $user->getKey()
                && $identity->provider !== OidcIdentity::PROVIDER));
    }

    /**
     * @throws ValidationException when it is the account's only way in
     */
    public function handle(User $user, SocialIdentity $identity): void
    {
        DB::transaction(function () use ($user, $identity): void {
            try {
                $this->unlink->handle($user, $identity->provider);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['provider' => [__('This is the only way into the account and it has no password. The person has to set a password first.')]]);
            }

            AfterCommit::dispatch(new AccountActionRecorded('identity.account.social-account-unlinked', (string) $user->id, ['provider' => $identity->provider]));
        });
    }
}
