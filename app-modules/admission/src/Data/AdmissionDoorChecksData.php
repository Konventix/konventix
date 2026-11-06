<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An event's door checks as the token API answers them: the whole ordered
 * list (D-ENT-05) and the limits it is saved under, so a client knows how
 * long a list and a label may be before it sends them.
 */
#[TypeScript]
final class AdmissionDoorChecksData extends Data
{
    /**
     * @param  list<EventDoorCheckData>  $checks
     */
    public function __construct(
        #[DataCollectionOf(EventDoorCheckData::class)]
        public readonly array $checks,
        public readonly int $maxChecks = EventDoorCheckData::MAX_CHECKS,
        public readonly int $labelMax = EventDoorCheckData::LABEL_MAX,
    ) {}
}
