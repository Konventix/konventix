<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Konventix\Competition\Rules\CompetitionOfCurrentBrand;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the "Competition widget" block (D-CMP-46): one
 * competition of the page's brand and an optional heading (the competition's
 * name when empty). Its state is read at render time, never stored.
 */
#[TypeScript]
final class CompetitionWidgetBlockData extends Data
{
    public function __construct(
        public readonly string $competitionId = '',
        #[Nullable, StringType, Max(120)]
        public readonly ?string $heading = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'competitionId' => ['required', 'string', 'ulid', new CompetitionOfCurrentBrand],
        ];
    }
}
