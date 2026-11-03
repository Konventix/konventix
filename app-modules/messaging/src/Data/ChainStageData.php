<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One configured stage on the chains page (#649 AP3): Support's escalation
 * stage plus the brand filter (D-NTF-03, null: every brand) and the on-call
 * target (D-NTF-10).
 */
#[TypeScript]
final class ChainStageData extends Data
{
    /**
     * @param  list<ChainMemberData>  $members
     * @param  list<string>  $groupIds
     * @param  list<string>  $roleKeys
     * @param  list<string>|null  $brandIds
     */
    public function __construct(
        public readonly int $position,
        public readonly int $delayMinutes,
        public readonly bool $pauseAtNight,
        public readonly array $members,
        public readonly array $groupIds,
        public readonly array $roleKeys,
        public readonly ?array $brandIds,
        public readonly bool $includesOnCall,
    ) {}
}
