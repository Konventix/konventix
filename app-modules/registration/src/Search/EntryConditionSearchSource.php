<?php

declare(strict_types=1);

namespace Konventix\Registration\Search;

use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Queries\EntryConditionsQuery;

/**
 * Entry conditions in the console search (#677): by name or key, read through
 * the list's `EntryConditionsQuery` (`registration.manage-entry-conditions`),
 * archived ones left out as the list leaves them. A condition without an event
 * applies to every event of its brand, so an event pick keeps those, as the
 * list's event filter does. A hit shows the name, the key and how many types
 * demand it.
 */
final class EntryConditionSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'registration';
    }

    public function type(): string
    {
        return 'entry-condition';
    }

    public function query(): string
    {
        return EntryConditionsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new EntryCondition)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(EntryConditionsQuery::class, $request->brandIds, $request->eventId),
            $request->term,
            ["{$table}.name", "{$table}.key"],
        )
            ->orderBy("{$table}.name")
            ->limit($request->limit)
            ->get();

        $label = __('Entry conditions');
        $results = [];

        /** @var EntryCondition $condition */
        foreach ($rows as $condition) {
            $count = (int) $condition->getAttribute('types_count');

            $results[] = new SearchResult(
                id: (string) $condition->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $condition->name,
                url: route('admin.entry-conditions.edit', $condition->getKey(), absolute: false),
                subtitle: $condition->key,
                snippet: trans_choice('{0} No types|{1} :count type|[2,*] :count types', $count, ['count' => $count]),
                exact: $condition->getKey() === Str::lower($request->term) || strcasecmp($condition->key, $request->term) === 0,
            );
        }

        return $results;
    }
}
