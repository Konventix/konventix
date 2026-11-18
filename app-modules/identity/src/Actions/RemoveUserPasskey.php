<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\AccountActionRecorded;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;

/**
 * Removes one of an account's passkeys on the console (#800), through the
 * package's own action like the owner's `RemovePasskey`. A passkey that is not
 * the account's is refused here as well, whoever found it. Removing a way in
 * lowers a protection, so it keeps the reach rule of an address change
 * (`ActsOnAccounts::tokenMayActOnAccount`). Audited
 * (`identity.account.passkey-removed`, the passkey's name).
 */
final class RemoveUserPasskey implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public function __construct(private readonly DeletePasskey $delete) {}

    public static function capability(): BackedEnum
    {
        return Permission::RemoveUserPasskey;
    }

    /** With no passkey given (the page asking "may I at all?") only the account is judged. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;
        $passkey = $arguments[1] ?? null;

        return $this->mayActOnAccounts($actor, $arguments)
            && $user instanceof User
            && $this->openAccount($user)
            && $this->tokenMayActOnAccount($actor, $user)
            && ($passkey === null || ($passkey instanceof Passkey && (string) $passkey->user_id === (string) $user->getKey()));
    }

    public function handle(User $user, Passkey $passkey): void
    {
        DB::transaction(function () use ($user, $passkey): void {
            ($this->delete)($user, $passkey);

            AfterCommit::dispatch(new AccountActionRecorded('identity.account.passkey-removed', (string) $user->id, ['name' => $passkey->name]));
        });
    }
}
