<?php

declare(strict_types=1);

namespace Konventix\Faq\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Faq\Access\VisibleFaqEntries;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The published categories of this brand's host. A category is only shown
 * when it has an entry the reader may see; the controller narrows to the
 * categories of the entries it read.
 *
 * @implements Query<FaqCategory>
 */
final class ViewableFaqCategoriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(VisibleFaqEntries::class)->categories();
    }
}
