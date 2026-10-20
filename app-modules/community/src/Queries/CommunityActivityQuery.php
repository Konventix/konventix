<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Models\Message;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * The room and shoutbox lines the activity card counts (step-5 §6, R72): of
 * the given brands (argument 0), narrowed to the console scope (fail-closed:
 * a person whose scope is not resolved reads nothing), not deleted.
 *
 * @implements Query<Message>
 */
final class CommunityActivityQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ModerateCommunity;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $brandIds);

        return Message::withoutBrandScope()
            ->whereIn('community_messages.brand_id', $brandIds)
            ->whereNull('community_messages.deleted_at');
    }
}
