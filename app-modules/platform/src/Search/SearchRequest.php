<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

/**
 * What a search source is asked (#677): the cleaned term (`LikeTerm::clean`,
 * at least two characters), the brands it may read (already narrowed to the
 * person's console scope and to the brands where the source's module is on),
 * how many rows it may return, and the selected event when the person narrowed
 * the search to one (D-SRC-08: a filter only narrows). A source whose rows
 * belong to no event keeps returning them; one whose rows belong to an event
 * returns only that event's.
 */
final readonly class SearchRequest
{
    /**
     * @param  list<string>  $brandIds
     */
    public function __construct(
        public string $term,
        public array $brandIds,
        public int $limit,
        public ?string $eventId = null,
    ) {}

    /**
     * @param  list<string>  $brandIds
     */
    public function withBrands(array $brandIds): self
    {
        return new self($this->term, $brandIds, $this->limit, $this->eventId);
    }
}
