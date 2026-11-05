<?php

declare(strict_types=1);

namespace Konventix\Staffing\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Queries\EventSummaryQuery;
use Konventix\Staffing\Queries\ShiftsQuery;
use Konventix\Staffing\Queries\TeamsQuery;

/**
 * Shifts in the console search (#677, D-SRC-09): title, read through the
 * `ShiftsQuery` the shift finder uses (`staffing.view-roster`, the brands in
 * reach). The roster board shows every shift of the event, drafts and
 * cancelled ones included, so a hit does too, with that state. A shift's day
 * and time cannot go in a row (an event time is printed on the event's clock,
 * never by the server), so a hit says which event and team it belongs to,
 * and the board it opens has the times. With an event picked (D-SRC-08) only
 * that event's shifts are found.
 */
final class ShiftSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'staffing';
    }

    public function type(): string
    {
        return 'staffing-shift';
    }

    public function query(): string
    {
        return ShiftsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $table = (new Shift)->getTable();

        $rows = LikeTerm::containsOrKey(
            $dispatcher->query(ShiftsQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.title"],
        )
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            ->orderByDesc("{$table}.starts_at")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // Two reads for the page, not two per row.
        $events = $dispatcher->query(EventSummaryQuery::class, $request->brandIds)
            ->whereIn('event_id', $rows->pluck('event_id')->unique()->values()->all())
            ->pluck('name', 'event_id');
        $teams = $dispatcher->query(TeamsQuery::class, $request->brandIds)
            ->whereIn('id', $rows->pluck('team_id')->unique()->values()->all())
            ->pluck('name', 'id');

        $label = __('Shifts');

        $results = [];

        foreach ($rows as $shift) {
            $results[] = new SearchResult(
                id: (string) $shift->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $shift->title,
                url: route('admin.events.staffing.index', $shift->event_id, absolute: false),
                subtitle: implode(' · ', array_filter([$events[$shift->event_id] ?? null, $teams[$shift->team_id] ?? null])),
                badge: match (true) {
                    $shift->isCancelled() => __('Called off'),
                    $shift->isPublished() => __('Published'),
                    default => __('Draft'),
                },
                badgeState: match (true) {
                    $shift->isCancelled() => SearchResult::STATE_DANGER,
                    $shift->isPublished() => SearchResult::STATE_OK,
                    default => null,
                },
                exact: $shift->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
