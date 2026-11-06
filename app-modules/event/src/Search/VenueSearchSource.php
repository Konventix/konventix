<?php

declare(strict_types=1);

namespace Konventix\Event\Search;

use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\EditableVenueQuery;
use Konventix\Event\Queries\VenuesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Venues in the console search (#677): name and city, read through the same
 * `VenuesAdminQuery` as the venue list (`event.view-venues`). A hit shows what
 * the list shows (name, address, city). It opens the venue's edit page when the
 * person may manage venues, and otherwise the list filtered to the venue: the
 * edit page is behind a capability the search must not promise. A venue
 * belongs to a brand, not an event, so an event pick leaves it unchanged.
 */
final class VenueSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'event';
    }

    public function type(): string
    {
        return 'venue';
    }

    public function query(): string
    {
        return VenuesAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $table = (new Venue)->getTable();

        $rows = LikeTerm::containsOrKey(
            $dispatcher->query(VenuesAdminQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name", "{$table}.city"],
        )
            ->orderBy("{$table}.name")
            ->limit($request->limit)
            ->get();

        $canEdit = $dispatcher->canQuery(EditableVenueQuery::class);
        $label = __('Venues');

        $results = [];

        foreach ($rows as $venue) {
            $results[] = new SearchResult(
                id: (string) $venue->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $venue->name,
                url: $canEdit
                    ? route('admin.venues.edit', $venue->getKey(), absolute: false)
                    : route('admin.venues.index', ['search' => $venue->name], absolute: false),
                subtitle: implode(', ', array_filter([$venue->address_line1, $venue->city], static fn (?string $part): bool => $part !== null && $part !== '')),
                exact: $venue->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
