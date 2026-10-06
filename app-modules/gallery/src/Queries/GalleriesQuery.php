<?php

declare(strict_types=1);

namespace Konventix\Gallery\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The galleries of the given brands (argument `[0]`: list of brand ULIDs — the
 * console passes the brands of its scope that run Gallery). The brand list
 * *is* the row authorization (ADR-0015 "Reads"); an empty list reads nothing.
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029). The list,
 * the finder behind every edit/update/delete/publish and the choices endpoint
 * all read through here.
 *
 * @implements Query<Gallery>
 */
final class GalleriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Gallery::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
