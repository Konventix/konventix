<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * The console search (#677, ADR-0099): every module's sources, asked for one
 * actor and one request.
 *
 * Copies `AttentionRegistry`'s guards. A source is asked only when its Query is
 * the actor's to run (`canQuery`, so a person without the capability gets no
 * group and no sign that one was left out), and only for the brands where its
 * module is on: the request's brands are narrowed per source by the per-brand
 * module gate, and a source left with no brand is skipped. Each source runs
 * inside a failure guard: one that throws is reported, loses its own group and
 * marks the answer `incomplete`; the other groups stay.
 *
 * **Bounded and in two passes (D-SRC-05).** Each pass of a source runs in its
 * own transaction with `SET LOCAL statement_timeout`, so a slow source fails
 * into the guard above and loses its group, not the search. `SET LOCAL` is
 * what PgBouncer's transaction pooling allows; a session `SET` would leak into
 * the next client of that server connection. The plain pass runs first. Only
 * when it returned too few rows, the term is long enough to be a typo of
 * something, and the source has name-like columns (`SearchPass`), the source
 * runs once more with similarity on; that pass returns the plain hits too,
 * ranked first (`LikeTerm::rank`), so its rows replace the first pass's.
 *
 * **One budget for the whole search.** The timeout above is per statement; with
 * about 35 sources and two passes each it would bound a search at over two
 * minutes, all inside one open transaction that holds a PgBouncer server
 * connection. `platform.search.total_budget_ms` bounds the search itself: each
 * pass gets at most the budget that is left (the statement timeout shrinks to
 * it, so the last query cannot overrun), fuzzy passes are the first to go (none
 * once half of the budget is spent), and once it is spent the remaining sources
 * are skipped and the answer is `incomplete`. A slow source still loses only
 * its own group.
 *
 * A singleton holding boot-time registrations only.
 */
final class SearchRegistry
{
    /**
     * Fewer plain rows than this and a source may look for similar values.
     * Measured on a name corpus: one plain hit is what the person typed,
     * adding "similar" people to it is noise ("mara" must not pull in "Maria").
     */
    public const int FUZZY_BELOW = 1;

    /** Less budget than this is left: no pass is started (a timeout of 0 would mean none). */
    private const float MIN_PASS_MS = 25.0;

    /** Shorter terms are too close to too many words to be a typo of one. */
    public const int FUZZY_MIN_LENGTH = 5;

    /** @var array<string, SearchSource> keyed by type */
    private array $sources = [];

    public function add(SearchSource $source): void
    {
        if (isset($this->sources[$source->type()])) {
            throw new InvalidArgumentException("Search type {$source->type()} is registered twice.");
        }

        $this->sources[$source->type()] = $source;
    }

    /**
     * The sources the actor may run for these brands, each with the brands its
     * module is on for. `$types` narrows to those type keys (empty: all).
     *
     * @param  list<string>  $brandIds
     * @param  list<string>  $types
     * @return list<array{source: SearchSource, brandIds: list<string>}>
     */
    public function sourcesFor(Actor $actor, array $brandIds, array $types = []): array
    {
        $gate = app(ModuleGate::class);
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $plan = [];

        foreach ($this->sources as $type => $source) {
            if ($types !== [] && ! in_array($type, $types, true)) {
                continue;
            }

            $brands = array_values(array_filter(
                $brandIds,
                static fn (string $brandId): bool => $gate->isActiveForBrand($source->module(), $brandId),
            ));

            if ($brands === [] || ! $dispatcher->canQuery($source->query())) {
                continue;
            }

            $plan[] = ['source' => $source, 'brandIds' => $brands];
        }

        return $plan;
    }

    /**
     * @param  list<string>  $types
     */
    public function search(Actor $actor, SearchRequest $request, array $types = []): SearchOutcome
    {
        $plan = $this->sourcesFor($actor, $request->brandIds, $types);

        if ($plan === []) {
            return new SearchOutcome([], false);
        }

        return $this->bounded(fn (): SearchOutcome => $this->searchAll($actor, $plan, $request));
    }

    /**
     * @param  list<array{source: SearchSource, brandIds: list<string>}>  $plan
     */
    private function searchAll(Actor $actor, array $plan, SearchRequest $request): SearchOutcome
    {
        $groups = [];
        $incomplete = false;
        // 0 or less: no total budget (the per-statement timeout still holds).
        $budget = (float) config('platform.search.total_budget_ms', 4000);
        $budget = $budget > 0 ? $budget : (float) PHP_INT_MAX;
        $started = hrtime(true);

        foreach ($plan as ['source' => $source, 'brandIds' => $brands]) {
            $left = $budget - (hrtime(true) - $started) / 1_000_000;

            if ($left < self::MIN_PASS_MS) {
                // Out of time: this source and every one after it is left out.
                $incomplete = true;

                break;
            }

            $narrowed = $request->withBrands($brands);

            try {
                $this->limitStatement($left);
                [$rows, $canBeFuzzy] = $this->run($source, $actor, $narrowed, false);
            } catch (Throwable $e) {
                // Never the original: its message can carry the term (D-SRC-07).
                report(SearchSourceFailure::of($source->type(), $e, $request->term));
                $incomplete = true;

                continue;
            }

            if ($canBeFuzzy && count($rows) < self::FUZZY_BELOW && mb_strlen($request->term) >= self::FUZZY_MIN_LENGTH) {
                $left = $budget - (hrtime(true) - $started) / 1_000_000;

                // The plain passes of the sources still to come matter more.
                if ($left < $budget / 2) {
                    $incomplete = true;
                } else {
                    try {
                        $this->limitStatement($left);
                        [$rows] = $this->run($source, $actor, $narrowed, true);
                    } catch (Throwable $e) {
                        // The plain answer stands; the group is only incomplete.
                        report(SearchSourceFailure::of($source->type(), $e, $request->term));
                        $incomplete = true;
                    }
                }
            }

            $capped = count($rows) >= $request->limit;
            $rows = array_slice($rows, 0, $request->limit);

            // An exact id or number hit sits on top; usort is stable (PHP 8).
            usort($rows, static fn (SearchResult $a, SearchResult $b): int => (int) $b->exact <=> (int) $a->exact);

            foreach ($this->groupByType($rows) as $group) {
                $groups[] = new SearchGroup($group['type'], $group['label'], $group['results'], $capped);
            }
        }

        return new SearchOutcome($groups, $incomplete);
    }

    /**
     * One pass of one source, in its own savepoint: a statement that times out
     * aborts a Postgres transaction, and rolling back to the savepoint lets the
     * next source go on.
     *
     * @return array{0: list<SearchResult>, 1: bool} the rows, and whether a fuzzy pass could add to them
     */
    private function run(SearchSource $source, Actor $actor, SearchRequest $request, bool $fuzzy): array
    {
        return DB::transaction(fn (): array => SearchPass::run($fuzzy, fn (): array => $source->results($actor, $request)));
    }

    /**
     * Opens the one transaction a search runs in and bounds its statements
     * with `SET LOCAL`: PgBouncer in transaction mode (the app's pooler) hands
     * the server connection to someone else at commit, so nothing set here
     * outlives the search. Inside a caller's transaction (tests) the settings
     * are put back by hand instead.
     *
     * @template T
     *
     * @param  Closure(): T  $search
     * @return T
     */
    private function bounded(Closure $search): mixed
    {
        $nested = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($search, $nested): mixed {
            /** @var object{timeout: string, similarity: string}|null $before */
            $before = $nested
                ? DB::selectOne("select current_setting('statement_timeout') as timeout, coalesce(current_setting('pg_trgm.word_similarity_threshold', true), '0.6') as similarity")
                : null;

            $this->bound((string) config('platform.search.statement_timeout_ms', 2000).'ms', (string) config('platform.search.word_similarity', 0.5));

            try {
                return $search();
            } finally {
                if ($before !== null) {
                    $this->bound($before->timeout, $before->similarity);
                }
            }
        });
    }

    /**
     * A pass may not run past the budget that is left: the statement timeout
     * is the smaller of the configured one and what remains. Only set when it
     * is the smaller, so most passes cost no extra round trip.
     */
    private function limitStatement(float $leftMs): void
    {
        $each = (int) config('platform.search.statement_timeout_ms', 2000);

        if ($leftMs < $each) {
            DB::select("select set_config('statement_timeout', ?, true)", [max(1, (int) floor($leftMs)).'ms']);
        }
    }

    private function bound(string $timeout, string $similarity): void
    {
        DB::select("select set_config('statement_timeout', ?, true), set_config('pg_trgm.word_similarity_threshold', ?, true)", [$timeout, $similarity]);
    }

    /**
     * @param  list<SearchResult>  $rows
     * @return list<array{type: string, label: string, results: list<SearchResult>}>
     */
    private function groupByType(array $rows): array
    {
        $by = [];

        foreach ($rows as $row) {
            $by[$row->type] ??= ['type' => $row->type, 'label' => $row->typeLabel, 'results' => []];
            $by[$row->type]['results'][] = $row;
        }

        return array_values($by);
    }
}
