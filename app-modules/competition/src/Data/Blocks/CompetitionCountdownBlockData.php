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
 * Stored payload of the "Signup countdown" block (D-CMP-46): the competition
 * whose `signup_closes_at` it counts down to, and an optional label above
 * the timer. The target is computed server-side from the competition.
 */
#[TypeScript]
final class CompetitionCountdownBlockData extends Data
{
    public function __construct(
        public readonly string $competitionId = '',
        #[Nullable, StringType, Max(120)]
        public readonly ?string $label = null,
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
