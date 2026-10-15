<?php

declare(strict_types=1);

namespace Konventix\Faq\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Faq\Access\VisibleFaqEntries;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The questions a reader of this brand's host may see (D-FAQ-04): published,
 * in a published category, and public for a visitor. A visitor reads as the
 * named `faq:public` system actor; the audience rule lives in the builder,
 * never in the actor.
 *
 * @implements Query<FaqEntry>
 */
final class ViewableFaqEntriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(VisibleFaqEntries::class)->query($actor->type === ActorType::User ? $actor->id : null);
    }
}
