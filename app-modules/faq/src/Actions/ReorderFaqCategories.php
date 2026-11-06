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
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Puts the brand's categories in the submitted order. The list must be
 * exactly the brand's current categories.
 */
final class ReorderFaqCategories implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
        return $this->mayActOnBrand($actor, (string) ($arguments[0] ?? ''));
    }

    /**
     * @param  list<string>  $orderedIds
     */
    public function handle(string $brandId, array $orderedIds): void
    {
        DB::transaction(function () use ($brandId, $orderedIds): void {
            $this->applyOrder(FaqCategory::withoutBrandScope()->forBrand($brandId), $orderedIds);

            $this->announceReorder('category', $brandId, $brandId);
        });
    }
}
