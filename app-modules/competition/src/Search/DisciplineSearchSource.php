<?php

declare(strict_types=1);

namespace Konventix\Competition\Search;

use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Disciplines in the console search (#677, D-SRC-06/09): name and slug, read
 * through the discipline list's own `DisciplinesAdminQuery`
 * (`competition.manage-disciplines`), which is also the edit page's finder, so
 * every hit opens. A discipline belongs to a brand and not to an event, so an
 * event pick leaves it unchanged.
 */
final class DisciplineSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'competition';
    }

    public function type(): string
    {
        return 'discipline';
    }

    public function query(): string
    {
        return DisciplinesAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Discipline)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(DisciplinesAdminQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name", "{$table}.slug"],
        )
            ->orderBy("{$table}.name")
            ->limit($request->limit)
            ->get();

        $label = __('Disciplines');

        $results = [];

        foreach ($rows as $discipline) {
            $results[] = new SearchResult(
                id: (string) $discipline->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $discipline->name,
                url: route('admin.disciplines.edit', $discipline->getKey(), absolute: false),
                subtitle: $discipline->slug,
                exact: $discipline->getKey() === strtolower($request->term) || strcasecmp($discipline->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
