<?php

declare(strict_types=1);

namespace Konventix\Agenda\Search;

use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\Track;
use Konventix\Agenda\Queries\BrandAgendaItemsQuery;
use Konventix\Agenda\Queries\EventSummariesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Search\Snippet;

/**
 * Programme items in the console search (#677, D-SRC-09): title and speaker,
 * read through `BrandAgendaItemsQuery` (`agenda.manage-agenda`), the editor's
 * capability across events. The editor has no search of its own, so the
 * columns are the ones its rows show and the public programme prints. A hit
 * shows the title, the event, the track and the speaker, and the item's state.
 * The speaker is on the public page, so a row is not `personal`. Descriptions
 * are long text and wait for the full-text slice. It opens the event's
 * programme editor; an item has no page of its own, and its time cannot go in
 * a row (an event time is printed on the event's clock, never by the server),
 * so the event and track are what tell two items apart.
 */
final class AgendaItemSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'agenda';
    }

    public function type(): string
    {
        return 'agenda-item';
    }

    public function query(): string
    {
        return BrandAgendaItemsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $table = (new AgendaItem)->getTable();

        $rows = LikeTerm::containsOrKey(
            $dispatcher->query(BrandAgendaItemsQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.title", "{$table}.speaker"],
            fullText: ["{$table}.title", "{$table}.description"],
        )
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            ->orderByRaw('coalesce(agenda_items.starts_at, agenda_items.ends_at) desc nulls last')
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // Two reads for the page, not two per row.
        $events = $dispatcher->query(EventSummariesQuery::class, $request->brandIds)
            ->whereIn('event_id', $rows->pluck('event_id')->unique()->values()->all())
            ->pluck('name', 'event_id');
        $tracks = Track::withoutBrandScope()
            ->whereIn('id', $rows->pluck('track_id')->filter()->unique()->values()->all())
            ->pluck('name', 'id');

        $label = __('Programme items');

        $results = [];

        foreach ($rows as $item) {
            $results[] = new SearchResult(
                id: (string) $item->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $item->title,
                url: route('admin.events.agenda.edit', $item->event_id, absolute: false),
                subtitle: implode(' · ', array_filter([
                    $events[$item->event_id] ?? null,
                    $item->track_id === null ? null : ($tracks[$item->track_id] ?? null),
                    $item->speaker,
                ], static fn (?string $part): bool => $part !== null && $part !== '')),
                badge: match ($item->state) {
                    ItemState::Draft => __('Draft'),
                    ItemState::Published => __('Published'),
                    ItemState::Cancelled => __('Called off'),
                },
                badgeState: match ($item->state) {
                    ItemState::Published => SearchResult::STATE_OK,
                    ItemState::Cancelled => SearchResult::STATE_DANGER,
                    ItemState::Draft => null,
                },
                snippet: Snippet::around($item->description, $request->term),
                exact: $item->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
