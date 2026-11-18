<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\AccountActionRecorded;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Sends the account's address its confirmation link again (#800), the link
 * `User::sendEmailVerificationNotification()` builds for the owner. Refused,
 * with a reason the console can show, where nothing could arrive: the address
 * is already confirmed, is a stand-in (#293) or is marked undeliverable (#529).
 * Audited (`identity.account.verification-resent`).
 */
final class ResendUserVerification implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::ResendUserVerification;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $this->mayActOnAccounts($actor, $arguments) && $user instanceof User && $this->openAccount($user);
    }

    /**
     * @throws ValidationException when no link could reach the person
     */
    public function handle(User $user): void
    {
        if ($user->email_verified_at !== null && ! $user->isEmailUndeliverable()) {
            throw ValidationException::withMessages(['email' => [__('This address is already confirmed.')]]);
        }

        if ($user->mustChangeEmail()) {
            throw ValidationException::withMessages(['email' => [__('Nothing can be sent to this address: it is a stand-in or marked as undeliverable.')]]);
        }

        $user->sendEmailVerificationNotification();

        AfterCommit::dispatch(new AccountActionRecorded('identity.account.verification-resent', (string) $user->id));
    }
}
