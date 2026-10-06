<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Konventix\Community\Actions\Concerns\NotifiesProfileOwner;
use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Profiles\ProfileFields;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;

/**
 * Asks Identity to reset parts of a profile (#110) and tells the owner. Community
 * owns neither the columns nor the images, so this Action emits the contract
 * event and writes nothing itself; Identity's listener does the reset after
 * the commit and announces the result with its own events. Tagline, status
 * emoji and links are the account's (cleared on every brand); avatar and banner
 * belong to the membership on `$brandId` only.
 */
final class RequestProfileFieldsReset implements AuthorizingAction
{
    use NotifiesProfileOwner;

    public static function capability(): BackedEnum
    {
        return Permission::ModerateInteractions;
    }

    /**
     * @param  list<string>  $fields
     */
    public function handle(string $userId, string $brandId, array $fields, string $reason, string $moderatorUserId): void
    {
        $fields = array_values(array_intersect(ProfileFields::KEYS, $fields));

        if ($fields === []) {
            throw new InvalidArgumentException('A reset names at least one profile field.');
        }

        $reason = Str::limit(trim($reason), 255, '');
        $event = new ProfileFieldsResetRequested($userId, $brandId, $fields, $moderatorUserId);

        // The owner's notice is registered BEFORE the event: after-commit callbacks
        // run in registration order, and an Identity listener that throws must not
        // leave the owner untold about a reset that was ordered.
        $told = $this->fieldsActuallyReset($userId, $brandId, $fields);

        if ($told !== []) {
            $this->notifyOwner($userId, $brandId, 'community.profile-fields-reset', $told, $reason);
        }

        DB::afterCommit(static fn () => event($event));
    }

    /**
     * What the owner is told: the account's columns always (they are cleared
     * wherever the person is known), the avatar and banner only when the person
     * is a member of `$brandId`, since those images belong to that membership
     * and there is nothing to reset without one.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function fieldsActuallyReset(string $userId, string $brandId, array $fields): array
    {
        $member = CommunityMember::withoutBrandScope()
            ->where('user_id', $userId)
            ->where('brand_id', $brandId)
            ->exists();

        return $member ? $fields : array_values(array_diff($fields, ['avatar', 'banner']));
    }
}
