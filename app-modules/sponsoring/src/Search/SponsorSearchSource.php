<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Queries\SponsorsQuery;

/**
 * Sponsors in the console search (#677, D-SRC-09): name, read through the
 * `SponsorsQuery` behind the sponsor list and its edit page
 * (`sponsoring.manage-sponsors`), so every hit opens. A hit shows what the list
 * shows without its logo and event count: the name, the website, the brand
 * when the person reaches several, and whether the sponsor is active. A
 * sponsor belongs to a brand, not an event, so an event pick leaves it
 * unchanged.
 */
final class SponsorSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'sponsoring';
    }

    public function type(): string
    {
        return 'sponsor';
    }

    public function query(): string
    {
        return SponsorsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Sponsor)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(SponsorsQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name"],
        )
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Sponsors');

        $results = [];

        foreach ($rows as $sponsor) {
            $brand = count($brands) > 1 ? ($brands[$sponsor->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $sponsor->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $sponsor->name,
                url: route('admin.sponsors.edit', $sponsor->getKey(), absolute: false),
                subtitle: $brand === null ? $sponsor->url : "{$sponsor->url} · {$brand}",
                badge: $sponsor->active ? __('Active') : __('Inactive'),
                badgeState: $sponsor->active ? SearchResult::STATE_OK : null,
                exact: $sponsor->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
