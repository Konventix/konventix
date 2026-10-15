<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Faq\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Faq\Actions\Concerns\WritesFaqContent;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Deletes one question; the audit row keeps its anchor.
 */
final class DeleteFaqEntry implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use WritesFaqContent;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(FaqEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $locked = FaqEntry::withoutBrandScope()->whereKey($entry->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $locked->delete();

            $this->announce('entry', 'deleted', $locked);
        });
    }
}
