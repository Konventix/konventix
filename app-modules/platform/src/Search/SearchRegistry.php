<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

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
 * A singleton holding boot-time registrations only.
 */
final class SearchRegistry
{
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
        $groups = [];
        $incomplete = false;

        foreach ($this->sourcesFor($actor, $request->brandIds, $types) as ['source' => $source, 'brandIds' => $brands]) {
            try {
                $rows = $source->results($actor, $request->withBrands($brands));
            } catch (Throwable $e) {
                report($e);
                $incomplete = true;

                continue;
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
