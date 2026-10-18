<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Support\Actions\Concerns\ChecksEscalationOperator;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\EscalationGroupWriter;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * Creates an escalation group for an operator (#495) — the half of the old
 * `SaveEscalationGroup` that took an operator id. Operator-only
 * (`support.manage-escalation`); the person must act for that operator. The
 * rules, the lock and the audit are the writer's.
 */
final class CreateEscalationGroup implements AuthorizesRows, AuthorizingAction
{
    use ChecksEscalationOperator;

    public function __construct(private readonly EscalationGroupWriter $writer) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEscalation;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $operatorId = $arguments['operatorId'] ?? $arguments[0] ?? null;

        return $this->mayActForOperator($actor, is_string($operatorId) ? $operatorId : null);
    }

    /**
     * @param  list<string>  $userIds
     */
    public function handle(string $operatorId, string $name, array $userIds): SupportEscalationGroup
    {
        return $this->writer->create($operatorId, $name, $userIds);
    }
}
