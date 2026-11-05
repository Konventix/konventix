<?php

declare(strict_types=1);

namespace Konventix\Staffing\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Queries\EventSummaryQuery;
use Konventix\Staffing\Queries\TeamsQuery;

/**
 * Teams in the console search (#677, D-SRC-09): name and area, read through
 * the `TeamsQuery` the teams page's finder uses (`staffing.view-roster`, the
 * brands in reach). A hit shows what the teams page shows, the name and the
 * area, and the event, since teams belong to one. It opens that event's teams
 * page. With an event picked (D-SRC-08) only that event's teams are found.
 */
final class TeamSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'staffing';
    }

    public function type(): string
    {
        return 'staffing-team';
    }

    public function query(): string
    {
        return TeamsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $table = (new Team)->getTable();

        $rows = LikeTerm::containsOrKey(
            $dispatcher->query(TeamsQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name", "{$table}.area"],
        )
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $events = $dispatcher->query(EventSummaryQuery::class, $request->brandIds)
            ->whereIn('event_id', $rows->pluck('event_id')->unique()->values()->all())
            ->pluck('name', 'event_id');

        $label = __('Teams');

        $results = [];

        foreach ($rows as $team) {
            $results[] = new SearchResult(
                id: (string) $team->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $team->name,
                url: route('admin.events.staffing.teams.index', $team->event_id, absolute: false),
                subtitle: implode(' · ', array_filter([$events[$team->event_id] ?? null, $team->area], static fn (?string $part): bool => $part !== null && $part !== '')),
                exact: $team->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
