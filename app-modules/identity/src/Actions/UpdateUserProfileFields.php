<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Data\AccountPreferencesData;
use Konventix\Identity\Data\AdminUpdateUserProfileData;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Events\AccountActionRecorded;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The console edits an account's profile fields and preferences (#800): the
 * fields of the owner's own profile form (`UpdateOwnProfile`) except name,
 * address, language, timezone (the account form's, `UpdateUserAccount`) and
 * username (the owner's to choose), plus the two typed preferences. Stored the
 * way the owner's save stores them, and announced with `UserProfileUpdated` so
 * every projection converges. Audited (`identity.account.profile-edited`, the
 * names of the fields that changed, never their values).
 */
final class UpdateUserProfileFields implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::EditUserProfile;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $this->mayActOnAccounts($actor, $arguments)
            && $user instanceof User
            && $this->openAccount($user);
    }

    public function handle(User $user, AdminUpdateUserProfileData $data): User
    {
        return DB::transaction(function () use ($user, $data): User {
            $user->fill([
                'tagline' => $data->tagline !== null && $data->tagline !== '' ? $data->tagline : null,
                'status_emoji' => $data->statusEmoji !== null && $data->statusEmoji !== '' ? $data->statusEmoji : null,
                'social_links' => array_filter($data->socialLinks ?? []) ?: null,
                'profile_visibility' => ProfileVisibility::from($data->visibility),
                'listed_in_attendees' => $data->listedInAttendees,
                'show_seat_publicly' => $data->showSeatPublicly,
                'preferences' => new AccountPreferencesData($data->emailNotifications, $data->consoleShortcuts),
            ]);

            $changed = array_keys($user->getDirty());

            if ($changed === []) {
                return $user;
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

            AfterCommit::dispatch(new AccountActionRecorded('identity.account.profile-edited', (string) $user->id, ['fields' => implode(',', $changed)]));

            return $user;
        });
    }
}
