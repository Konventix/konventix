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
 * Creates a notice group for an operator (#649 AP3). Operator-only
 * (`messaging.manage-notice-chains`); the person must act for that operator.
 * The rules, the lock and the audit are the writer's.
 */
final class CreateNoticeGroup implements AuthorizesRows, AuthorizingAction
{
    use ChecksNoticeChainOperator;

    public function __construct(private readonly NoticeGroupWriter $writer) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $operatorId = $arguments['operatorId'] ?? $arguments[0] ?? null;

        return $this->mayActForOperator($actor, is_string($operatorId) ? $operatorId : null);
    }

    /**
     * @param  list<string>  $userIds
     */
    public function handle(string $operatorId, string $name, array $userIds): NoticeGroup
    {
        return $this->writer->create($operatorId, $name, $userIds);
    }
}
