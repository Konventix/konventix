<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Konventix\Community\Actions\Concerns\NotifiesProfileOwner;
use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Community\Profiles\ModerationReach;
use Konventix\Community\Profiles\ProfileFields;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Brands\BrandMemberLookup;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

/**
 * Asks Identity to reset parts of a profile (#110) and tells the owner. Community
 * owns neither the columns nor the images, so this Action emits the contract
 * event and writes nothing itself; Identity's listener does the reset after
 * the commit and announces the result with its own events. Tagline, status
 * emoji and links are the account's (cleared when the person is known to the
 * moderator's operator, #431); avatar and banner
 * belong to the membership on `$brandId` only.
 */
final class RequestProfileFieldsReset implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use NotifiesProfileOwner;

    public static function capability(): BackedEnum
    {
        return Permission::ModerateInteractions;
    }

    /**
     * Row rule: the brand is inside the moderator's console reach (Community on
     * there); the system actor (ResolveReport after its own gate) passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System
            || app(ModerationReach::class)->allows((string) $arguments[1]);
    }

    /**
     * @param  list<string>  $fields
     * @return list<string> the requested fields that are left alone (the person is not a member of the moderator's operator)
     */
    public function handle(string $userId, string $brandId, array $fields, string $reason, ?string $moderatorUserId): array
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

        return array_values(array_diff($fields, $told));
    }

    /**
     * What the owner is told: the account's columns only when the person is a
     * member of a brand of `$brandId`'s operator (Identity applies the same
     * rule: a moderator does not reach other operators' people), the avatar and
     * banner only when they are a member of `$brandId` itself, since those
     * images belong to that membership.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function fieldsActuallyReset(string $userId, string $brandId, array $fields): array
    {
        $operatorId = Brand::query()->whereKey($brandId)->value('operator_id');
        $brandIds = $operatorId === null
            ? [$brandId]
            : Brand::query()->where('operator_id', $operatorId)->pluck('id')->map(strval(...))->values()->all();

        // The same rule Identity applies when it resets (ResetProfileFields): one
        // membership source, behind Platform's lookup, so told and done agree.
        $members = app(BrandMemberLookup::class)->memberBrandIds($userId, $brandIds);

        if ($members === []) {
            return [];
        }

        return in_array($brandId, $members, true) ? $fields : array_values(array_diff($fields, ['avatar', 'banner']));
    }
}
