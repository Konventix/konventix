<?php

declare(strict_types=1);

namespace Konventix\Resources\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Queries\PlansAdminQuery;
use Konventix\Resources\Support\PlanConsoleReader;

/**
 * Seating plans in the console search (#677): the name, as the plans list
 * searches it, read through the same `PlansAdminQuery`
 * (`resources.manage-plans`). That capability opens the list and the editor
 * alike, so a hit links to the editor. A hit shows the list's event, floor and
 * place count, and whether the plan is published (the publication date is not
 * carried: a row has no dates). A plan belongs to an event, so a picked event
 * narrows the hits to its plans.
 */
final class PlanSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'resources';
    }

    public function type(): string
    {
        return 'plan';
    }

    public function query(): string
    {
        return PlansAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Plan)->getTable();

        // Not the plan's document: it is the largest column of the table.
        $plans = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(PlansAdminQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name"],
        )
            ->select(["{$table}.id", "{$table}.brand_id", "{$table}.event_id", "{$table}.name", "{$table}.floor_label", "{$table}.published_at"])
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        // The list's own two grouped reads for the whole page: event names and place counts.
        $figures = app(PlanConsoleReader::class)->listFigures($plans, $request->brandIds);
        $label = __('Seating plans');

        $results = [];

        foreach ($plans as $plan) {
            $places = (int) ($figures['placeCounts'][$plan->getKey()] ?? 0);
            $published = $plan->published_at !== null;

            $results[] = new SearchResult(
                id: (string) $plan->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $plan->name,
                url: route('admin.plans.edit', $plan->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([
                    $figures['eventNames'][$plan->event_id] ?? null,
                    $plan->floor_label,
                    trans_choice(':count place|:count places', $places),
                ], static fn (mixed $part): bool => $part !== null && $part !== '')),
                badge: $published ? __('Published') : __('Draft'),
                badgeState: $published ? SearchResult::STATE_OK : null,
                exact: $plan->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
