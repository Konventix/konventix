<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Search\SearchGroup;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The rows of one type in a console search answer (#677). `capped`: the source
 * returned as many rows as it was allowed, so "All" may show more.
 */
#[TypeScript]
final class SearchGroupData extends Data
{
    /**
     * @param  list<SearchResultData>  $results
     */
    public function __construct(
        public readonly string $type,
        public readonly string $label,
        public readonly int $count,
        public readonly bool $capped,
        #[DataCollectionOf(SearchResultData::class)]
        public readonly array $results,
    ) {}

    public static function ofGroup(SearchGroup $group): self
    {
        return new self(
            type: $group->type,
            label: $group->label,
            count: $group->count(),
            capped: $group->capped,
            results: array_map(SearchResultData::ofResult(...), $group->results),
        );
    }
}
