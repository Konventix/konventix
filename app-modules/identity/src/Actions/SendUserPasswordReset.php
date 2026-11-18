<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\Password;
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
 * Sends the account's address a password-reset link (#800), through the same
 * broker and mail as the "forgot password" form: the person chooses the new
 * password, the console never sees or sets one. Refused where nothing could
 * arrive (a stand-in or undeliverable address) and while the broker's own
 * throttle holds. Audited (`identity.account.password-reset-sent`).
 */
final class SendUserPasswordReset implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::SendUserPasswordReset;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $this->mayActOnAccounts($actor, $arguments) && $user instanceof User && $this->openAccount($user);
    }

    /**
     * @throws ValidationException when no link could be sent
     */
    public function handle(User $user): void
    {
        if ($user->mustChangeEmail()) {
            throw ValidationException::withMessages(['email' => [__('Nothing can be sent to this address: it is a stand-in or marked as undeliverable.')]]);
        }

        $status = Password::broker((string) config('fortify.passwords', 'users'))->sendResetLink(['email' => $user->email]);

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages(['email' => [$status === Password::RESET_THROTTLED
                ? __('A link was sent a moment ago. Wait a little before sending another.')
                : __('The link could not be sent.')]]);
        }

        AfterCommit::dispatch(new AccountActionRecorded('identity.account.password-reset-sent', (string) $user->id));
    }
}
