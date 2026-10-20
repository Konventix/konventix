<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Comments the moderation console may act on: the console scope's brands (a
 * sibling's comment answers 404).
 *
 * @implements Query<InteractionComment>
 */
final class ModerationCommentsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ModerateInteractions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return InteractionComment::withoutBrandScope()
            ->whereIn((new InteractionComment)->qualifyColumn('brand_id'), app(ConsoleScope::class)->brandIds());
    }
}
