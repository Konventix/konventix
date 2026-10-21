<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Konventix\Competition\Rules\EventOfCurrentBrand;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the "Competitions of an event" block (D-CMP-46): one
 * event of the page's brand and an optional heading. The competitions
 * themselves are read at render time; a page never stores a state or a count.
 */
#[TypeScript]
final class CompetitionListBlockData extends Data
{
    public function __construct(
        public readonly string $eventId = '',
        #[Nullable, StringType, Max(120)]
        public readonly ?string $heading = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'eventId' => ['required', 'string', 'ulid', new EventOfCurrentBrand],
        ];
    }
}
