<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Search\SearchOutcome;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The answer of the console search (#677), for the palette (JSON) and the results
 * page (Inertia prop) alike. `scope` is the scope actually searched (`all`,
 * `brand` or `event`), which may be narrower-or-equal to the one asked for;
 * `incomplete` says a source failed and some results may be missing; `tooShort`
 * says no source ran because the term was under two characters.
 */
#[TypeScript]
final class ConsoleSearchData extends Data
{
    /**
     * @param  list<SearchGroupData>  $groups
     */
    public function __construct(
        public readonly string $term,
        public readonly string $scope,
        public readonly bool $tooShort,
        public readonly bool $incomplete,
        public readonly int $total,
        #[DataCollectionOf(SearchGroupData::class)]
        public readonly array $groups,
    ) {}

    public static function ofOutcome(string $term, string $scope, ?SearchOutcome $outcome): self
    {
        return new self(
            term: $term,
            scope: $scope,
            tooShort: $outcome === null,
            incomplete: $outcome->incomplete ?? false,
            total: $outcome?->total() ?? 0,
            groups: array_map(SearchGroupData::ofGroup(...), $outcome->groups ?? []),
        );
    }
}
