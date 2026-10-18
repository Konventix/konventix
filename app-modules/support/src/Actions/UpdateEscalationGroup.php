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
 * Saves an existing escalation group — name and member list in one save
 * (#495). Operator-only; the group must be the current operator's. A group
 * deleted while the save waited for the lock is a `ModelNotFoundException`
 * (404), not a foreign-key failure — the writer's.
 */
final class UpdateEscalationGroup implements AuthorizesRows, AuthorizingAction
{
    use ChecksEscalationOperator;

    public function __construct(private readonly EscalationGroupWriter $writer) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEscalation;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActForOperator($actor, $this->operatorOfGroup($arguments));
    }

    /**
     * @param  list<string>  $userIds
     */
    public function handle(SupportEscalationGroup $group, string $name, array $userIds): SupportEscalationGroup
    {
        return $this->writer->update($group, $name, $userIds);
    }
}
