<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

/**
 * The rows of one type in an answer. `capped` says the source returned as many
 * rows as it was allowed, so there may be more than `count()`.
 */
final readonly class SearchGroup
{
    /**
     * @param  list<SearchResult>  $results
     */
    public function __construct(
        public string $type,
        public string $label,
        public array $results,
        public bool $capped,
    ) {}

    public function count(): int
    {
        return count($this->results);
    }
}
