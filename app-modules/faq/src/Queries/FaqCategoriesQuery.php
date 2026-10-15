<?php

declare(strict_types=1);

namespace Konventix\Faq\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The FAQ categories of the given brands (argument `[0]`: list of brand ULIDs — the
 * console passes the brands of its scope that run FAQ). The brand list *is*
 * the row authorization (ADR-0015 "Reads"); an empty list reads nothing.
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<FaqCategory>
 */
final class FaqCategoriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return FaqCategory::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
