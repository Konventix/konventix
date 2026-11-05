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
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\QuotasAdminQuery;

/**
 * Quotas in the console search (#677): by name, read through the quota list's
 * `QuotasAdminQuery` (`registration.manage-quotas`). A hit shows the name,
 * the units taken against the capacity and the types drawing on it, as the
 * list does. A quota belongs to a brand, not an event, so an event pick leaves
 * it unchanged. The quota page has no row page of its own: the hit opens the
 * list filtered to its name.
 */
final class QuotaSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'registration';
    }

    public function type(): string
    {
        return 'quota';
    }

    public function query(): string
    {
        return QuotasAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Quota)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(QuotasAdminQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name"],
        )
            ->orderBy("{$table}.name")
            ->limit($request->limit)
            ->get();

        $label = __('Quotas');
        $results = [];

        /** @var Quota $quota */
        foreach ($rows as $quota) {
            $types = $quota->registrationTypes->map(fn (RegistrationType $type): string => $type->name)->implode(', ');

            $results[] = new SearchResult(
                id: (string) $quota->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $quota->name,
                url: route('admin.quotas.index', ['search' => $quota->name], absolute: false),
                subtitle: "{$quota->consumed} / {$quota->capacity}",
                snippet: $types === '' ? null : $types,
                exact: $quota->getKey() === Str::lower($request->term),
            );
        }

        return $results;
    }
}
