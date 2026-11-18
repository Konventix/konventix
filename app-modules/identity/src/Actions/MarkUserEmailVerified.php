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

/**
 * Marks the account's current address as confirmed without the link (#800):
 * the person confirmed at the door or with support. The same stamp the
 * account form's "mark verified" writes with a new address
 * (`UpdateUserAccount`); idempotent. It makes the address count as verified
 * for every gate, so it is held to the same reach rule as an address change
 * (`ActsOnAccounts::tokenMayActOnAccount`), and an address marked
 * undeliverable or a stand-in is refused (clear the mark or change the address
 * first). Audited (`identity.account.email-marked-verified`).
 */
final class MarkUserEmailVerified implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::VerifyUserEmail;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $this->mayActOnAccounts($actor, $arguments)
            && $user instanceof User
            && $this->openAccount($user)
            && $this->tokenMayActOnAccount($actor, $user);
    }

    /**
     * @return bool whether this call made the transition
     */
    public function handle(User $user): bool
    {
        return DB::transaction(function () use ($user): bool {
            if ($user->email_verified_at !== null || $user->mustChangeEmail()) {
                return false;
            }

            $user->forceFill(['email_verified_at' => now()])->save();

            AfterCommit::dispatch(new AccountActionRecorded('identity.account.email-marked-verified', (string) $user->id));

            return true;
        });
    }
}
