<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Data\AdminUpdateUserData;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\UserEmailChangedByOperator;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Mail\AuthMailer;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\PlaceholderEmail;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Throwable;

/**
 * Operator-side account edit. Changing the email un-verifies it, and
 * `UserProfileUpdated` carries the current values so read models
 * (Messaging's recipients, Registration's registrants) stay in sync
 * (ADR-0004).
 *
 * #529: a changed address is also audited (`UserEmailChangedByOperator`) and
 * confirmed the way a self-service change is — a signed link goes to the new
 * address (built on the brand's host, `AuthMailer`), unless the operator marks
 * the address verified, in which case `email_verified_at` is set and nothing
 * is sent. An API token (#742) or a console user (#747) changes an address only on an account whose
 * capabilities it holds itself (`ActsOnAccounts::tokenMayActOnAccount`).
 * The link goes out after the commit: the Messaging read model has
 * the new address by then. Any change of `email` also clears the
 * "undeliverable" mark (`User`'s saving hook).
 *
 * #748 (D-V1-16): the address the account LOST hears about it, every time and
 * also when the new one is marked verified (`AuthMailer::sendEmailChangedNotice`,
 * contractual, the new address masked, nobody named). Not to a placeholder or
 * an address already marked undeliverable, and not for a change of case only
 * (the same address, U6); Messaging refuses a suppressed one. It follows the
 * commit and can never undo the change: a failed send is logged at error
 * level and swallowed (#718). Not sent from here by a queued listener on
 * `UserEmailChangedByOperator`: that would serialize the old address into the
 * queue and `failed_jobs`, where an erasure does not reach.
 */
final class UpdateUserAccount implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::ManageUsers;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $this->mayActOnAccounts($actor, $arguments)
            && $user instanceof User
            && $this->tokenMayActOnAccount($actor, $user);
    }

    public function handle(User $user, AdminUpdateUserData $data): User
    {
        $sendLink = false;
        $noticeTo = null;

        DB::transaction(function () use ($user, $data, &$sendLink, &$noticeTo): void {
            $previousEmail = $user->email;
            // Read before `save()`: the saving hook clears the mark with the address.
            $previousUndeliverable = $user->isEmailUndeliverable();

            $user->fill([
                'name' => $data->name,
                'email' => $data->email,
                // Empty hands the person back to the brand's language
                // (ADR-0068 §4).
                'locale' => $data->locale === '' ? null : $data->locale,
                // Empty means "no zone of their own" (#243), not an empty
                // string an `Intl` call would then throw on.
                'timezone' => $data->timezone === '' ? null : $data->timezone,
            ]);

            $emailChanged = $user->isDirty('email');
            $markedVerified = $emailChanged && $data->markVerified;

            if ($emailChanged) {
                $user->forceFill(['email_verified_at' => $markedVerified ? now() : null]);
            }

            $user->save();

            event(new UserProfileUpdated(
                userId: $user->id,
                email: $user->email,
                displayName: $user->name,
                username: $user->username,
                tagline: $user->tagline,
                statusEmoji: $user->status_emoji,
                socialLinks: $user->social_links ?? [],
                visibility: $user->profile_visibility->value,
                listedInAttendees: $user->listed_in_attendees,
                locale: $user->locale,
                updatedAt: now()->toIso8601String(),
                showSeatPublicly: $user->show_seat_publicly,
            ));

            if ($emailChanged) {
                event(new UserEmailChangedByOperator(
                    userId: $user->id,
                    oldEmail: $previousEmail,
                    newEmail: $user->email,
                    markedVerified: $markedVerified,
                    actorUserId: $this->actingUserId(),
                ));
            }

            $sendLink = $emailChanged && ! $markedVerified;

            if ($emailChanged
                && ! $previousUndeliverable
                && ! PlaceholderEmail::is($previousEmail)
                && mb_strtolower($previousEmail) !== mb_strtolower($user->email)) {
                $noticeTo = $previousEmail;
            }
        });

        if ($noticeTo !== null) {
            $this->noticeOldAddress($user, $noticeTo);
        }

        if ($sendLink) {
            $user->sendEmailVerificationNotification();
        }

        return $user;
    }

    /**
     * After the commit (an outer transaction defers it to its own): the change
     * is done, so nothing here may undo it.
     */
    private function noticeOldAddress(User $user, string $oldEmail): void
    {
        DB::afterCommit(function () use ($user, $oldEmail): void {
            try {
                app(AuthMailer::class)->sendEmailChangedNotice($user, $oldEmail);
            } catch (Throwable $exception) {
                Log::error('The notice to the old address could not be sent.', [
                    'user_id' => $user->id,
                    'reason' => $exception->getMessage(),
                ]);
            }
        });
    }
}
