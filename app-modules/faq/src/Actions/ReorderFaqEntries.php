<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Faq\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Faq\Actions\Concerns\ReordersFaqRows;
use Konventix\Faq\Actions\Concerns\WritesFaqContent;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Puts one category's questions in the submitted order. The list must be
 * exactly the category's current questions.
 */
final class ReorderFaqEntries implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use ReordersFaqRows;
    use WritesFaqContent;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  list<string>  $orderedIds
     */
    public function handle(FaqCategory $category, array $orderedIds): void
    {
        $brandId = (string) $category->getAttributes()['brand_id'];

        DB::transaction(function () use ($category, $orderedIds, $brandId): void {
            $this->applyOrder(FaqEntry::withoutBrandScope()->where('category_id', $category->getKey()), $orderedIds);

            $this->announceReorder('entry', (string) $category->getKey(), $brandId);
        });
    }
}
