<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The whole stage list `PUT /admin/support/escalation` replaces (#464). An
 * empty list is valid: it returns the operator to the fallback. The stage
 * cap is `SaveEscalationStages::MAX_STAGES`, enforced there.
 */
#[TypeScript]
final class EscalationStagesInputData extends Data
{
    /**
     * @param  list<EscalationStageInputData>  $stages
     */
    public function __construct(
        public readonly array $stages,
    ) {}
}
