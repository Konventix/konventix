<?php

declare(strict_types=1);

namespace Konventix\Content\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Content\Models\Author;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * Content's author read model (ADR-0004): the display name and the public
 * handle of whoever wrote an entry. Not brand-owned, so it needs no escape
 * from `BrandScope`, and the handle is exactly what a byline shows anyone, so
 * the capability is `Authenticated` (spec D2): the console index and the
 * public pages read it alike, a visitor as the named `content:public` actor.
 *
 * @implements Query<Author>
 */
final class AuthorsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Author::query();
    }
}
