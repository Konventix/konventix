<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Events\ConsoleSearchPerformed;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * The one server-side search of the console (#677): the palette's JSON endpoint
 * and the results page both call it, so they cannot drift apart.
 *
 * Scope (D-SRC-08): the person's `ConsoleScope::brandIds()` is the widest view,
 * so an operator-level person reaches all brands of their operator and a
 * brand-level person the one active brand, even with roles on two. The `scope`
 * choice only narrows that: `brand` to the brand picked in the selection bar,
 * `event` additionally to the picked event. A choice that has nothing to narrow
 * to (no brand picked, a picked brand outside the reach) falls back one level
 * and the answer says which scope it really used. A term shorter than
 * `MIN_CHARACTERS`, not counting combining marks, runs no source at all.
 *
 * Audit (D-SRC-07): when any returned row carries personal data, one
 * `ConsoleSearchPerformed` goes out, with counts and without the term.
 */
final class ConsoleSearch
{
    public const int MIN_CHARACTERS = 2;

    public const int DEFAULT_LIMIT = 10;

    public const int MAX_LIMIT = 50;

    public const string SCOPE_ALL = 'all';

    public const string SCOPE_BRAND = 'brand';

    public const string SCOPE_EVENT = 'event';

    public function __construct(
        private readonly SearchRegistry $registry,
        private readonly ConsoleScope $scope,
        private readonly ConsoleSelection $selection,
    ) {}

    /**
     * @param  list<string>  $types  narrow to these type keys (empty: every type the person may search)
     * @return array{term: string, scope: string, outcome: SearchOutcome|null}
     */
    public function run(Actor $actor, string $rawTerm, string $scope = self::SCOPE_ALL, array $types = [], int $limit = self::DEFAULT_LIMIT): array
    {
        $term = LikeTerm::clean($rawTerm);
        [$effective, $brandIds, $eventId] = $this->resolveScope($scope);

        // Marks alone fold to nothing in `unaccent()` (two combining accents are
        // the pattern `%%`, which matches every row), so they do not count.
        if (mb_strlen((string) preg_replace('/\p{M}+/u', '', $term)) < self::MIN_CHARACTERS) {
            return ['term' => $term, 'scope' => $effective, 'outcome' => null];
        }

        $outcome = $this->registry->search(
            $actor,
            new SearchRequest($term, $brandIds, max(1, min($limit, self::MAX_LIMIT)), $eventId),
            $types,
        );

        if ($outcome->personalCount() > 0) {
            AfterCommit::dispatch(new ConsoleSearchPerformed(
                resultCount: $outcome->total(),
                personalCount: $outcome->personalCount(),
                scope: $effective,
                brandCount: count($brandIds),
                brandId: count($brandIds) === 1 ? $brandIds[0] : null,
            ));
        }

        return ['term' => $term, 'scope' => $effective, 'outcome' => $outcome];
    }

    /**
     * @return array{0: string, 1: list<string>, 2: string|null} the effective scope, its brands, its event
     */
    private function resolveScope(string $wanted): array
    {
        $reach = $this->scope->brandIds();
        $picked = $this->selection->brandId();
        $brandPicked = $picked !== null && in_array($picked, $reach, true);

        if ($wanted === self::SCOPE_ALL || ! $brandPicked) {
            return [self::SCOPE_ALL, $reach, null];
        }

        $eventId = $this->selection->eventId();

        if ($wanted === self::SCOPE_EVENT && $eventId !== null) {
            return [self::SCOPE_EVENT, [$picked], $eventId];
        }

        return [self::SCOPE_BRAND, [$picked], null];
    }
}
