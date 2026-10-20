<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\InteractionComment;

/**
 * A comment the signed-in person may act on (step-5 Task 11 ruling 4): of
 * the ambient brand, visible — or pending and their own (a held reply its
 * author can still delete). Anything else answers 404, as `ResolvesComment`
 * decided; the subject's own read rule is `Subjects::resolve()`'s.
 *
 * @implements Query<InteractionComment>
 */
final class VisibleCommentQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return InteractionComment::query()->where(fn (Builder $shown) => $shown
            ->where('state', CommentState::Visible)
            ->orWhere(fn (Builder $own) => $own->where('state', CommentState::Pending)->where('author_user_id', $actor->id)));
    }
}
