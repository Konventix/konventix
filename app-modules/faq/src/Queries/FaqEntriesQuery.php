<?php

declare(strict_types=1);

namespace Konventix\Faq\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The FAQ entries of the given brands (argument `[0]`: list of brand ULIDs — the
 * console passes the brands of its scope that run FAQ). The brand list *is*
 * the row authorization (ADR-0015 "Reads"); an empty list reads nothing.
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * Argument `[1]`, when given, is a category `reference`: the entries narrow to
 * the categories of those brands that carry it (the Token API's
 * `?category=` filter). The subselect is the Query's, not the controller's.
 *
 * @implements Query<FaqEntry>
 */
final class FaqEntriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        /** @var string|null $categoryReference */
        $categoryReference = $arguments[1] ?? null;

        return FaqEntry::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->when($categoryReference !== null, fn (Builder $entries) => $entries->whereIn(
                'category_id',
                FaqCategory::withoutBrandScope()->whereIn('brand_id', $brandIds)->where('reference', $categoryReference)->select('id'),
            ));
    }
}
