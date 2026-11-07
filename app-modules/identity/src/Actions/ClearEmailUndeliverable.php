<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\UserEmailUndeliverableCleared;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Lifts the undeliverable mark (#529) without a new address: the console's
 * "Markierung aufheben" and the listener for a lifted suppression. The
 * account stays unverified - `email_verified_at` is not restored; the person
 * confirms the address again like any unverified account.
 * `$onlyIfReason` makes the clear conditional on the stored reason, which is
 * how a lifted suppression clears a bounce mark (`hard_bounce` or
 * `soft_bounce_repeated`) and leaves an `operator` mark alone. Returns true when it cleared something; a new
 * address clears the state silently through `User::booted()` instead.
 */
final class ClearEmailUndeliverable implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::ManageUsers;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        // A mark forces an address change on the account, so a token gets the same
        // reach limit as a lock or an address change (#742); a person and the bounce
        // listener (system) are not limited.
        return $this->mayActOnAccounts($actor, $arguments)
            && $user instanceof User
            && $this->tokenMayActOnAccount($actor, $user);
    }

    public function handle(User $user, ?string $onlyIfReason = null): bool
    {
        $cleared = DB::transaction(function () use ($user, $onlyIfReason): bool {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isEmailUndeliverable()) {
                return false;
            }

            $previous = (string) $locked->email_undeliverable_reason;

            if ($onlyIfReason !== null && $previous !== $onlyIfReason) {
                return false;
            }

            $locked->forceFill([
                'email_undeliverable_at' => null,
                'email_undeliverable_reason' => null,
            ])->save();

            AfterCommit::dispatch(new UserEmailUndeliverableCleared(
                userId: (string) $locked->getKey(),
                previousReasonCode: $previous,
                clearedAt: now()->toIso8601String(),
                actorUserId: $this->actingUserId(),
            ));

            return true;
        });

        $user->refresh();

        return $cleared;
    }
}
