<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The operator zone's data-subject request figures (step-5 §6): open
 * requests, how many are past their statutory deadline, the nearest
 * deadline as a calendar day (`Y-m-d`), and the queue's URL.
 */
#[TypeScript]
final class SubjectRequestsCardData extends Data
{
    public function __construct(
        public readonly int $open,
        public readonly int $overdue,
        public readonly ?string $nearestDeadline,
        public readonly string $url,
    ) {}
}
