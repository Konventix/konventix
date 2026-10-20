<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * #285: what merging `$otherEmail` into `$survivor` would move and where it
 * would collide. Runs the merge's own write path in a transaction it rolls
 * back (`MergeUserAccounts::preview()`), so it is the dry run of the same
 * operation and carries the same capability and row rule (step-5 R55). It
 * sends no mail and leaves nothing behind.
 */
final class PreviewAccountMerge implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public function __construct(private readonly MergeUserAccounts $merge) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageUsers;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnAccounts($actor, $arguments);
    }

    public function handle(User $survivor, string $otherEmail, User $performedBy): AccountMergeReport
    {
        return $this->merge->preview($survivor, $otherEmail, $performedBy);
    }
}
