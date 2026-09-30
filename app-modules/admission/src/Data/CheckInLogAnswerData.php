<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One door-check answer stored on a check-in, as written: the raw check key,
 * whether it was confirmed or refused, and whether the check came from the
 * ticket type or the event. The key is carried through even when the check
 * has since been removed from the type or the event, so the log can still
 * show the answer. `label` is the check's current label (the ticket's own
 * conditions for `type`, the event's door checks for `event`); `null` means the
 * check no longer exists ("removed check").
 */
#[TypeScript]
final class CheckInLogAnswerData extends Data
{
    public function __construct(
        public readonly string $key,
        #[LiteralTypeScriptType("'confirmed' | 'refused'")]
        public readonly string $outcome,
        #[LiteralTypeScriptType("'type' | 'event'")]
        public readonly string $source,
        public readonly ?string $label = null,
    ) {}
}
