<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Konventix\Messaging\Actions\Concerns\ChecksNoticeChainOperator;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Messaging\Notices\NoticeGroupWriter;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Saves an existing notice group — name and member list in one save
 * (#649 AP3). Operator-only; the group must be the current operator's. A
 * group deleted while the save waited for the lock is a 404, not a
 * foreign-key failure — the writer's.
 */
final class UpdateNoticeGroup implements AuthorizesRows, AuthorizingAction
{
    use ChecksNoticeChainOperator;

    public function __construct(private readonly NoticeGroupWriter $writer) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActForOperator($actor, $this->operatorOfGroup($arguments));
    }

    /**
     * @param  list<string>  $userIds
     */
    public function handle(NoticeGroup $group, string $name, array $userIds): NoticeGroup
    {
        return $this->writer->update($group, $name, $userIds);
    }
}
