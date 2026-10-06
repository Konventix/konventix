<?php

declare(strict_types=1);

namespace Konventix\Content\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * What a reader of this brand's host may see (spec D2): the entries that are
 * live (`scopeLive()` — state *and* date, a scheduled one is not live until
 * promoted) under the ambient `BrandScope`, and for anyone who is not a
 * signed-in person only those addressed to everyone. A visitor reads as the
 * named `content:public` actor, so "not signed in" is exactly "not a user
 * actor", and the audience rule lives here once instead of in every
 * controller method. A refusal is "no row", which the controller answers
 * with 404 — an entry that exists but is not for you looks like one that
 * does not.
 *
 * @implements Query<ContentEntry>
 */
final class PublicEntriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $live = ContentEntry::query()->live();

        return $actor->type === ActorType::User ? $live : $live->where('audience', Audience::Everyone);
    }
}
