<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `competition/blocks/CompetitionListBlock`: the
 * event's published competitions with the state of their signup. `found:
 * false` is the graceful shape for an event the block may not show (unknown,
 * another brand's, not publicly listed): the component renders nothing.
 */
#[TypeScript]
final class CompetitionListBlockResolvedData extends Data
{
    /**
     * @param  list<CompetitionCardData>  $competitions
     */
    public function __construct(
        public readonly bool $found,
        public readonly ?string $heading,
        public readonly ?string $eventName,
        /** The event's tournament overview, relative to the brand's host. */
        public readonly ?string $eventUrl,
        public readonly ?string $timezone,
        #[DataCollectionOf(CompetitionCardData::class)]
        public readonly array $competitions,
    ) {}

    public static function notFound(): self
    {
        return new self(found: false, heading: null, eventName: null, eventUrl: null, timezone: null, competitions: []);
    }
}
