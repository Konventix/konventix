<?php

declare(strict_types=1);

namespace Konventix\Gallery\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission as PlatformPermission;

/**
 * The same galleries as `GalleriesQuery`, for the block editors: anyone who
 * composes pages may ask the choices endpoint, not only gallery managers. The
 * endpoint tries `GalleriesQuery` first and falls back here, so a person
 * holding neither still gets the dispatcher's refusal.
 *
 * @implements Query<Gallery>
 */
final class PageEditorGalleriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return PlatformPermission::ManageStaticPages;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(GalleriesQuery::class)->for($actor, ...$arguments);
    }
}
