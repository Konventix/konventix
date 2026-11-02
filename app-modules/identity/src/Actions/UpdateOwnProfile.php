<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Data\ProfileUpdateData;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The profile form (`settings/profile`) saved by the account holder (step-5
 * R52). Moved out of `ProfileController::update()` unchanged: a changed
 * address loses its verification, and `UserProfileUpdated` tells the read
 * models (contract event for read-model consumers, SPEC.md, ADR-0004,
 * carrying the current values so replays project idempotently), now after
 * the commit, under the actor who saved.
 *
 * A changed address also gets its confirmation link, sent after the commit
 * like `UpdateUserAccount` does since #529 (#648): clearing the verification
 * without mailing the new address left the person with a banner that read as
 * if a link was already on its way. A change of letter case alone is the same
 * address (U6 from #529, as in `User::booted()`), so it keeps the verification
 * and sends nothing.
 */
final class UpdateOwnProfile implements AuthorizesRows, AuthorizingAction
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

    public function handle(User $user, ProfileUpdateData $data): User
    {
        $sendLink = false;

        $user = DB::transaction(function () use ($user, $data, &$sendLink): User {
            $user->fill([
                'name' => $data->name,
                'email' => $data->email,
                'username' => $data->username,
                'tagline' => $data->tagline !== '' ? $data->tagline : null,
                'status_emoji' => $data->statusEmoji !== '' ? $data->statusEmoji : null,
                'social_links' => array_filter($data->socialLinks ?? []) ?: null,
                'profile_visibility' => ProfileVisibility::from($data->visibility),
                'listed_in_attendees' => $data->listedInAttendees,
                'show_seat_publicly' => $data->showSeatPublicly,
                'timezone' => $data->timezone === '' ? null : $data->timezone,
                'locale' => $data->locale === '' ? null : $data->locale,
            ]);

            $sendLink = $user->isDirty('email')
                && mb_strtolower((string) $user->email) !== mb_strtolower((string) $user->getOriginal('email'));

            if ($sendLink) {
                $user->email_verified_at = null;
            }

            $user->save();

            AfterCommit::dispatch(new UserProfileUpdated(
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

            return $user;
        });

        if ($sendLink) {
            $user->sendEmailVerificationNotification();
        }

        return $user;
    }
}
