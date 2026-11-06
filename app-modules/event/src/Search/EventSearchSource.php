<?php

declare(strict_types=1);

namespace Konventix\Event\Search;

use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Search\Snippet;

/**
 * Events in the console search (#677): name and slug, read through the same
 * `EventsAdminQuery` as the events list (`event.view-events`), so the person
 * finds what the list would show them. A hit shows what the list shows except
 * the date, which a row cannot carry (an event time is printed on the event's
 * clock by the page, never by the server). With an event picked (D-SRC-08) only
 * that event is found.
 */
final class EventSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'event';
    }

    public function type(): string
    {
        return 'event';
    }

    public function query(): string
    {
        return EventsAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $events = app(ActionDispatcher::class)->as($actor)->query(EventsAdminQuery::class, $request->brandIds);
        $table = (new Event)->getTable();

        $rows = LikeTerm::containsOrKey($events, $request->term, ["{$table}.name", "{$table}.slug"], fullText: ["{$table}.description"])
            ->when($request->eventId !== null, fn ($query) => $query->whereKey($request->eventId))
            ->orderByDesc("{$table}.starts_at")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Events');

        $results = [];

        foreach ($rows as $event) {
            $brand = count($brands) > 1 ? ($brands[$event->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $event->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $event->name,
                url: route('admin.events.show', $event->getKey(), absolute: false),
                subtitle: $brand === null ? $event->slug : "{$event->slug} · {$brand}",
                badge: $this->stateLabel($event->state),
                badgeState: match ($event->state) {
                    EventLifecycleState::Published, EventLifecycleState::Running => SearchResult::STATE_OK,
                    EventLifecycleState::Cancelled => SearchResult::STATE_DANGER,
                    default => null,
                },
                snippet: Snippet::around($event->description, $request->term),
                exact: $event->getKey() === strtolower($request->term) || strcasecmp($event->slug, $request->term) === 0,
            );
        }

        return $results;
    }

    private function stateLabel(EventLifecycleState $state): string
    {
        return match ($state) {
            EventLifecycleState::Draft => __('Draft'),
            EventLifecycleState::Announced => __('Announced'),
            EventLifecycleState::Published => __('Published'),
            EventLifecycleState::Running => __('Running'),
            EventLifecycleState::Concluded => __('Concluded'),
            EventLifecycleState::Archived => __('Archived'),
            // Not commerce's "Cancelled": an event is abgesagt (labels.ts).
            EventLifecycleState::Cancelled => __('Called off'),
        };
    }
}
