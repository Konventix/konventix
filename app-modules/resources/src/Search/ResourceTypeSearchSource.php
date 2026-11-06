<?php

declare(strict_types=1);

namespace Konventix\Resources\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\ResourceTypesAdminQuery;
use Konventix\Resources\Support\ResourceTypeConsoleReader;

/**
 * Seating categories (resource types) in the console search (#677): the name,
 * as the categories list searches it, read through the same
 * `ResourceTypesAdminQuery` (`resources.manage-resource-types`), which opens the
 * list and the edit page alike. A hit shows the list's slug, event and
 * bookable place count. A category belongs to an event, so a picked event
 * narrows the hits to its categories.
 */
final class ResourceTypeSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'resources';
    }

    public function type(): string
    {
        return 'resource-type';
    }

    public function query(): string
    {
        return ResourceTypesAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new ResourceType)->getTable();

        $types = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(ResourceTypesAdminQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name"],
        )
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        // The list's own two grouped reads for the whole page: event names and bookable places.
        $figures = app(ResourceTypeConsoleReader::class)->listFigures($types, $request->brandIds);
        $label = __('Seating categories');

        $results = [];

        foreach ($types as $type) {
            $places = (int) ($figures['placeCounts'][$type->getKey()] ?? 0);

            $results[] = new SearchResult(
                id: (string) $type->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $type->name,
                url: route('admin.resource-types.edit', $type->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([
                    $type->slug,
                    $figures['eventNames'][$type->event_id] ?? null,
                    trans_choice(':count bookable place|:count bookable places', $places),
                ], static fn (mixed $part): bool => $part !== null && $part !== '')),
                exact: $type->getKey() === strtolower($request->term) || strcasecmp($type->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
