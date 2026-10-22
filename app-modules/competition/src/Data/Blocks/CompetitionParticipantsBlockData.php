<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Konventix\Competition\Rules\CompetitionOfCurrentBrand;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the "Participants" block (D-CMP-46): one competition of
 * the page's brand, an optional heading, and whether each team's players are
 * listed under its name (the organizer may show team names only).
 */
#[TypeScript]
final class CompetitionParticipantsBlockData extends Data
{
    public function __construct(
        public readonly string $competitionId = '',
        #[Nullable, StringType, Max(120)]
        public readonly ?string $heading = null,
        #[BooleanType]
        public readonly bool $showMembers = true,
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
