<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `competition/blocks/CompetitionCountdownBlock`:
 * the competition's card — its `state` and `signupClosesAt` are what the
 * countdown reads — under an optional label. The component counts down only
 * while the state is inside the window and a close is set; every other state
 * is a sentence, "closed" included, so a closed signup never shows a timer.
 */
#[TypeScript]
final class CompetitionCountdownBlockResolvedData extends Data
{
    public function __construct(
        public readonly bool $found,
        public readonly ?string $label,
        public readonly ?string $eventName,
        public readonly ?string $timezone,
        public readonly ?CompetitionCardData $competition,
    ) {}

    public static function notFound(): self
    {
        return new self(found: false, label: null, eventName: null, timezone: null, competition: null);
    }
}
