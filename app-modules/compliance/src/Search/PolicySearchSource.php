<?php

declare(strict_types=1);

namespace Konventix\Compliance\Search;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Queries\PoliciesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Policies in the console search (#677): name and slug, as the policy list
 * searches them, read through the same `PoliciesAdminQuery`
 * (`compliance.view-policies`), which opens the list and the editor alike. A hit
 * shows the list's slug and brand, "Operator-wide" for a text no brand owns.
 *
 * An operator-wide policy has no brand (`brand_id` is null) and every brand
 * inherits it, so a brand-level person finds it too, as the list shows it to
 * them (`PoliciesAdminQuery`: "null or in the reach"). A narrowing to a picked
 * brand keeps it for the same reason, as the list's brand filter does. A policy
 * belongs to no event.
 */
final class PolicySearchSource implements SearchSource
{
    public function module(): string
    {
        return 'compliance';
    }

    public function type(): string
    {
        return 'policy';
    }

    public function query(): string
    {
        return PoliciesAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Policy)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(PoliciesAdminQuery::class),
            $request->term,
            ["{$table}.name", "{$table}.slug"],
        )
            ->where(fn (Builder $brand) => $brand->whereNull("{$table}.brand_id")->orWhereIn("{$table}.brand_id", $request->brandIds))
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Policies');
        $operatorWide = (string) __('Operator-wide');

        $results = [];

        foreach ($rows as $policy) {
            $owner = $policy->isOperatorWide() ? $operatorWide : ($brands[$policy->brand_id] ?? null);

            $results[] = new SearchResult(
                id: (string) $policy->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $policy->name,
                url: route('admin.policies.edit', $policy->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([$policy->slug, $owner])),
                exact: $policy->getKey() === strtolower($request->term) || strcasecmp($policy->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
