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
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Removes the account's second factor (#800) — the support case "I lost my
 * phone and my recovery codes" — through Fortify's own action, so the secret,
 * the recovery codes and the confirmation go together. The person enrols
 * again on their own. It lowers an account's protection, so it is held to the
 * reach rule of an address change (`ActsOnAccounts::tokenMayActOnAccount`).
 * Idempotent; audited only when something was removed
 * (`identity.account.two-factor-reset`).
 */
final class ResetUserTwoFactor implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public function __construct(private readonly DisableTwoFactorAuthentication $disable) {}

    public static function capability(): BackedEnum
    {
        return Permission::ResetUserTwoFactor;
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
     * @return bool whether there was a second factor to remove
     */
    public function handle(User $user): bool
    {
        return DB::transaction(function () use ($user): bool {
            if ($user->two_factor_secret === null && $user->two_factor_recovery_codes === null && $user->two_factor_confirmed_at === null) {
                return false;
            }

            ($this->disable)($user);

            AfterCommit::dispatch(new AccountActionRecorded('identity.account.two-factor-reset', (string) $user->id));

            return true;
        });
    }
}
