<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Community\Events\ProfileUnhidden;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Profiles\ModerationReach;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;

/**
 * Lifts a profile block on one brand from the console (#110). The row check
 * says the brand is inside the moderator's console scope (and Community is on
 * there); a system actor passes. Returns whether anything changed. A token
 * (#737) passes no moderator: the audit entry names it from the ambient actor.
 */
final class UnhideProfile implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    public static function capability(): BackedEnum
    {
        return Permission::ModerateInteractions;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System
            || app(ModerationReach::class)->allows((string) $arguments[1]);
    }

    public function handle(string $userId, string $brandId, ?string $moderatorUserId): bool
    {
        $lifted = DB::transaction(function () use ($userId, $brandId): bool {
            $member = CommunityMember::withoutBrandScope()
                ->where('user_id', $userId)
                ->where('brand_id', $brandId)
                ->lockForUpdate()
                ->first();

            if ($member === null || ! $member->isHidden()) {
                return false;
            }

            $member->forceFill(['hidden_at' => null, 'hidden_by_user_id' => null, 'hidden_reason' => null])->save();

            return true;
        });

        if ($lifted) {
            $event = new ProfileUnhidden($userId, $brandId, $moderatorUserId, now()->toIso8601String());
            AfterCommit::dispatch($event);
        }

        return $lifted;
    }
}
