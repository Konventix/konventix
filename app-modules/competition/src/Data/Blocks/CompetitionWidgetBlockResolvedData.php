<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `competition/blocks/CompetitionWidgetBlock`: one
 * competition's card under a heading (the editor's, else the competition's
 * name in the component). `found: false` renders nothing — a competition
 * that is unknown, another brand's, a draft, or of an event that is not
 * publicly listed.
 */
#[TypeScript]
final class CompetitionWidgetBlockResolvedData extends Data
{
    public function __construct(
        public readonly bool $found,
        public readonly ?string $heading,
        public readonly ?string $eventName,
        public readonly ?string $timezone,
        public readonly ?CompetitionCardData $competition,
    ) {}

    public static function notFound(): self
    {
        return new self(found: false, heading: null, eventName: null, timezone: null, competition: null);
    }
}
