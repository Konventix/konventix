<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One configured stage on the escalation settings page.
 */
#[TypeScript]
final class EscalationStageData extends Data
{
    /**
     * @param  list<EscalationMemberData>  $members
     */
    public function __construct(
        public readonly int $position,
        public readonly int $delayMinutes,
        public readonly bool $pauseAtNight,
        public readonly array $members,
    ) {}
}
