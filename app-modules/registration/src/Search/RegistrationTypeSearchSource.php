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
use Konventix\Registration\Lookups\ConsoleEventSummaries;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\RegistrationTypesAdminQuery;

/**
 * Registration types in the console search (#677): by name, read through the
 * types list's `RegistrationTypesAdminQuery`
 * (`registration.manage-registration-types`). A hit shows the name, its event
 * and how many registrations it holds, as the list does. A type belongs to one
 * event, so an event pick narrows it with the list's own event filter.
 */
final class RegistrationTypeSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'registration';
    }

    public function type(): string
    {
        return 'registration-type';
    }

    public function query(): string
    {
        return RegistrationTypesAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new RegistrationType)->getTable();

        // The list's default order is two correlated sorts on the event; the
        // search wants the name, so it is dropped (`reorder()`).
        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(RegistrationTypesAdminQuery::class, $request->brandIds, $request->eventId),
            $request->term,
            ["{$table}.name"],
        )
            ->reorder()
            ->orderBy("{$table}.name")
            ->limit($request->limit)
            ->get();

        $events = app(ConsoleEventSummaries::class)->byEventIds(array_values(array_unique($rows->pluck('event_id')->all())));
        $label = __('Registration types');
        $results = [];

        /** @var RegistrationType $type */
        foreach ($rows as $type) {
            $count = (int) $type->getAttribute('registrations_count');

            $results[] = new SearchResult(
                id: (string) $type->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $type->name,
                url: route('admin.registration-types.edit', $type->getKey(), absolute: false),
                subtitle: $events->get($type->event_id)?->name,
                snippet: trans_choice('{0} No registrations|{1} :count registration|[2,*] :count registrations', $count, ['count' => $count]),
                exact: $type->getKey() === Str::lower($request->term),
            );
        }

        return $results;
    }
}
