<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\UserEmailMarkedUndeliverable;
use Konventix\Identity\Mail\AuthMailer;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UndeliverableReason;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Marks an account's address undeliverable (#529): sets both columns, clears
 * `email_verified_at` (so the existing `verified` gates bite like they do for
 * #293), announces `UserEmailMarkedUndeliverable` and leaves one in-app
 * notice - on the transition unmarked -> marked only, whatever the source (a
 * bounce through the listener, or the console). Marking a marked account
 * changes nothing and returns false, so a second suppression event can never
 * send a second notice; mark -> clear -> mark is a fresh transition and does.
 *
 * Written in the ADR-0015 standard already although Identity converts in
 * 0.31.0: the bounce listener dispatches it as a system actor.
 */
final class MarkEmailUndeliverable implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    /**
     * @param  string  $reasonCode  a `UndeliverableReason` value
     * @param  ?string  $note  the operator's free text; goes into the event and the audit entry only
     * @return bool true when this call made the transition
     *
     * @throws \ValueError for a reason that is not a `UndeliverableReason`
     */
    public function handle(User $user, string $reasonCode, ?string $note = null): bool
    {
        $reason = UndeliverableReason::from($reasonCode);

        $fresh = DB::transaction(function () use ($user, $reason, $note): bool {
            // The lock makes "fresh" a single decision: two concurrent events
            // for the same address produce one transition and one notice.
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isEmailUndeliverable()) {
                return false;
            }

            $markedAt = now();

            $locked->forceFill([
                'email_undeliverable_at' => $markedAt,
                'email_undeliverable_reason' => $reason->value,
                'email_verified_at' => null,
            ])->save();

            AfterCommit::dispatch(new UserEmailMarkedUndeliverable(
                userId: (string) $locked->getKey(),
                reasonCode: $reason->value,
                markedAt: $markedAt->toIso8601String(),
                actorUserId: $this->actingUserId(),
                note: $note,
            ));

            DB::afterCommit(static fn () => app(AuthMailer::class)->sendEmailUndeliverableNotice($locked));

            return true;
        });

        $user->refresh();

        return $fresh;
    }
}
