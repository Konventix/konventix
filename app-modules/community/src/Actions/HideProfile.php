<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Konventix\Community\Actions\Concerns\NotifiesProfileOwner;
use Konventix\Community\Events\ProfileHidden;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Profiles\ModerationReach;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;

/**
 * Blocks a profile (#110): nobody can open it until it is unblocked, its
 * owner included. Reachable only through `ResolveReport` (a profile report
 * resolved as "subject removed"), which dispatches it as a system actor after
 * its own `moderate-interactions` gate; the capability below is Platform's
 * `moderate-interactions` for the audit and for any other caller.
 *
 * Idempotent: a second block keeps the first moderator, reason and time and
 * notifies nobody. The block is per person AND brand: it hides the member row
 * of `$brandId` — the brand the report was filed on, also the audit entry's
 * and the owner notice's brand — and nothing on the person's other brands.
 */
final class HideProfile implements AuthorizesRows, AuthorizingAction
{
    use NotifiesProfileOwner;

    public const int MAX_REASON_LENGTH = 255;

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

    public function handle(string $userId, string $brandId, string $reason, string $moderatorUserId): void
    {
        $reason = Str::limit(trim($reason), self::MAX_REASON_LENGTH, '');

        if ($reason === '') {
            throw new InvalidArgumentException('A block needs a reason; the owner is shown it.');
        }

        $hidden = DB::transaction(function () use ($userId, $brandId, $reason, $moderatorUserId): bool {
            $member = CommunityMember::withoutBrandScope()
                ->where('user_id', $userId)
                ->where('brand_id', $brandId)
                ->lockForUpdate()
                ->first();

            if ($member === null || $member->isHidden()) {
                return false;
            }

            // All three together, off `$fillable` on purpose: only this Action sets them.
            $member->forceFill([
                'hidden_at' => now(),
                'hidden_by_user_id' => $moderatorUserId,
                'hidden_reason' => $reason,
            ])->save();

            return true;
        });

        if (! $hidden) {
            return;
        }

        $event = new ProfileHidden($userId, $brandId, $moderatorUserId, now()->toIso8601String());
        DB::afterCommit(static fn () => event($event));

        $this->notifyOwner($userId, $brandId, 'community.profile-blocked', [], $reason);
    }
}
