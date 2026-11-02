<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

/**
 * What one stage names, unresolved (D-ESC-02, D-NTF-10): accounts, notice
 * groups, role keys and the on-call roster as an operator configures them,
 * plus the capability holders and operator admins a default stage names.
 * Who they mean for a given notice is `ChainStages::resolve()`'s question,
 * asked when the stage fires.
 */
final readonly class ChainStageTargets
{
    /**
     * @param  list<string>  $userIds
     * @param  list<string>  $groupIds
     * @param  list<string>  $roleKeys
     * @param  list<string>  $permissions
     */
    public function __construct(
        public array $userIds = [],
        public array $groupIds = [],
        public array $roleKeys = [],
        public bool $onCall = false,
        public array $permissions = [],
        public bool $operatorAdmins = false,
    ) {}

    public function isEmpty(): bool
    {
        return $this->userIds === [] && $this->groupIds === [] && $this->roleKeys === []
            && ! $this->onCall && $this->permissions === [] && ! $this->operatorAdmins;
    }
}
