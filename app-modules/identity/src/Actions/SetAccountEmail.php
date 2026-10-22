<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Replace the address of an account that must change it with the one the
 * person typed: a placeholder (#293) or an undeliverable one (#529), see
 * `User::mustChangeEmail()`.
 *
 * Deliberately narrower than `ProfileController::update()`: it touches the
 * address alone, and only on an account that must change it — an account
 * with a working address changes it on the profile form, where the change is
 * one edit among others. The address stays unverified until the
 * link is followed; the projection event goes out at once so Messaging's
 * read model already knows the real address when that link is sent.
 */
final class SetAccountEmail implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isOwnAccount($actor, $arguments);
    }

    public function handle(User $user, string $email): void
    {
        DB::transaction(function () use ($user, $email): void {
            $user->forceFill([
                'email' => $email,
                'email_verified_at' => null,
            ])->save();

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
        });

        $user->sendEmailVerificationNotification();
    }
}
