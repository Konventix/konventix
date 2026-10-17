<?php

declare(strict_types=1);

namespace Konventix\Support\Escalation;

/**
 * What one stage names, unresolved: accounts, escalation groups and role
 * keys. Who they mean for a given request is `EscalationStages::resolve()`'s
 * question, asked at stage time (#495).
 */
final readonly class EscalationTargets
{
    /**
     * @param  list<string>  $userIds
     * @param  list<string>  $groupIds
     * @param  list<string>  $roleKeys
     */
    public function __construct(
        public array $userIds = [],
        public array $groupIds = [],
        public array $roleKeys = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->userIds === [] && $this->groupIds === [] && $this->roleKeys === [];
    }
}
