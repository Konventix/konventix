<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

/**
 * What the registry answers: groups in registration order, whether a source
 * failed (`incomplete`, so the page can say results may be missing), and
 * whether any row carries personal data (the audit entry's trigger, D-SRC-07).
 */
final readonly class SearchOutcome
{
    /**
     * @param  list<SearchGroup>  $groups
     */
    public function __construct(
        public array $groups,
        public bool $incomplete = false,
    ) {}

    public function total(): int
    {
        return array_sum(array_map(static fn (SearchGroup $group): int => $group->count(), $this->groups));
    }

    public function personalCount(): int
    {
        $count = 0;

        foreach ($this->groups as $group) {
            foreach ($group->results as $result) {
                $count += $result->personal ? 1 : 0;
            }
        }

        return $count;
    }
}
