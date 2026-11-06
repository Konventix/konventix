<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Queries\StaticPagesAdminQuery;

/**
 * Static pages in the console search (#677, D-SRC-09): title and slug, as the
 * page list searches them, read through its `StaticPagesAdminQuery`
 * (`platform.view-static-pages`). A hit shows what the list shows without its
 * update time: the title, the slug, the brand when the person reaches several,
 * and whether the page is published. It opens the editor, which reads through
 * that same Query (its saves are the Actions' own capability), so a person who
 * may only view pages can open it. A page belongs to a brand, not an event, so
 * an event pick leaves it unchanged. The page's blocks are long text for the
 * full-text slice.
 */
final class StaticPageSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'platform';
    }

    public function type(): string
    {
        return 'static-page';
    }

    public function query(): string
    {
        return StaticPagesAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new StaticPage)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(StaticPagesAdminQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.title", "{$table}.slug"],
        )
            ->orderBy("{$table}.title")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Pages');

        $results = [];

        foreach ($rows as $page) {
            $brand = count($brands) > 1 ? ($brands[$page->brand_id] ?? null) : null;
            $published = $page->published_at !== null;

            $results[] = new SearchResult(
                id: (string) $page->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $page->title,
                url: route('admin.pages.edit', $page->getKey(), absolute: false),
                subtitle: $brand === null ? $page->slug : "{$page->slug} · {$brand}",
                badge: $published ? __('Published') : __('Draft'),
                badgeState: $published ? SearchResult::STATE_OK : null,
                exact: $page->getKey() === strtolower($request->term) || strcasecmp($page->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
