<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Faq\Actions\Concerns\WritesFaqContent;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Support\FaqMediaUsages;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * A category goes empty, or together with its questions when the caller says
 * so (the console asks for confirmation). The foreign key cascades the
 * questions; one audit row names the category.
 */
final class DeleteFaqCategory implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use WritesFaqContent;

    public function __construct(private readonly FaqMediaUsages $usages) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(FaqCategory $category, bool $withEntries = false): void
    {
        DB::transaction(function () use ($category, $withEntries): void {
            $locked = FaqCategory::withoutBrandScope()->whereKey($category->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $count = FaqEntry::withoutBrandScope()->where('category_id', $locked->getKey())->count();

            if (! $withEntries && $count > 0) {
                throw ValidationException::withMessages([
                    'category' => __('This category still has questions. Delete them first or confirm deleting all of them.'),
                ]);
            }

            foreach (FaqEntry::withoutBrandScope()->where('category_id', $locked->getKey())->lockForUpdate()->get() as $entry) {
                $this->usages->releaseAll($entry);
                $entry->delete();

                $this->announce('entry', 'deleted', $entry);
            }

            $locked->delete();

            $this->announce('category', 'deleted', $locked);
        });
    }
}
