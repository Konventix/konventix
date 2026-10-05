<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Konventix\Community\Actions\Concerns\NotifiesProfileOwner;
use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Community\Profiles\ProfileFields;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;

/**
 * Asks Identity to reset parts of a profile (#110) and tells the owner. Community
 * owns neither the columns nor the images, so this Action emits the contract
 * event and writes nothing itself; Identity's listener does the reset after
 * the commit and announces the result with its own events.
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

        DB::afterCommit(static fn () => event($event));

        $this->notifyOwner($userId, $brandId, 'community.profile-fields-reset', $fields, $reason);
    }
}
