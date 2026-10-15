<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One escalation stage that fired for a request: when, who was told and who
 * could not be (no access to the request).
 */
#[TypeScript]
final class SupportEscalationRowData extends Data
{
    /**
     * @param  list<SupportEscalationPersonData>  $notified
     * @param  list<SupportEscalationPersonData>  $skipped
     */
    public function __construct(
        public readonly int $stagePosition,
        public readonly string $escalatedAt,
        public readonly array $notified,
        public readonly array $skipped,
    ) {}
}
