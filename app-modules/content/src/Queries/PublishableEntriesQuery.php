<?php

declare(strict_types=1);

namespace Konventix\Content\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The entries a console publisher may publish, unpublish or archive (spec Part D).
 * Three Queries share one builder because the three console surfaces were gated by three
 * different capabilities — `ViewEntries` for the list, `ManageEntries` for the
 * editor, the test mail and the saves, `PublishEntries` for the lifecycle
 * endpoints — and ADR-0015 puts the capability on the Query, not on the
 * controller. `PublishableEntriesQuery` is the lifecycle endpoints'.
 *
 * `withoutBrandScope()` is the console escape (ADR-0029): on the admin host
 * `BrandScope` hardens to zero rows, and for a brand user it narrows to the
 * brand they work in. The finder (`->findOrFail($id)`) reads through the same
 * builder.
 *
 * @implements Query<ContentEntry>
 */
final class PublishableEntriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::PublishEntries;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return ContentEntry::withoutBrandScope();
    }
}
