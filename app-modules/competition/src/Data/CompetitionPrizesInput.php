<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The prize form's one save (competition sponsors and prizes design §4):
 * the whole list in display order. The lengths are D-CSP-02's; `list`
 * refuses an object-shaped body that would store its keys as positions,
 * and a competition lists at most `MAX` prizes (ruling R7). That a picture
 * and a sponsor belong to the competition's brand is
 * `SaveCompetitionPrizes`' check.
 */
#[TypeScript]
final class CompetitionPrizesInput extends Data
{
    public const int MAX = 30;

    /**
     * @param  list<CompetitionPrizeInput>  $prizes
     */
    public function __construct(
        #[DataCollectionOf(CompetitionPrizeInput::class)]
        public readonly array $prizes = [],
    ) {}

    /**
     * Written out in full, nested keys included: a key named here replaces
     * the generated rules.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'prizes' => ['present', 'array', 'list', 'max:'.self::MAX],
            'prizes.*' => ['array'],
            'prizes.*.placement' => ['required', 'string', 'max:60'],
            'prizes.*.prize' => ['required', 'string', 'max:160'],
            'prizes.*.description' => ['nullable', 'string', 'max:500'],
            'prizes.*.imageMediaId' => ['nullable', 'string', 'ulid'],
            'prizes.*.sponsorId' => ['nullable', 'string', 'ulid'],
        ];
    }
}
