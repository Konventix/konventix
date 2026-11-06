<?php

declare(strict_types=1);

namespace Konventix\Faq\Search;

use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * FAQ categories in the console search (#677, D-SRC-09): the category name,
 * read through the `FaqCategoriesQuery` behind the FAQ index and the category
 * editor (`faq.manage-entries`), so every hit opens. A hit shows the name, the
 * slug and whether the category is published. A category belongs to a brand,
 * not an event, so an event pick leaves it unchanged.
 */
final class FaqCategorySearchSource implements SearchSource
{
    public function module(): string
    {
        return 'faq';
    }

    public function type(): string
    {
        return 'faq-category';
    }

    public function query(): string
    {
        return FaqCategoriesQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new FaqCategory)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(FaqCategoriesQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.title"],
        )
            ->orderBy("{$table}.title")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $label = __('FAQ categories');

        $results = [];

        foreach ($rows as $category) {
            $published = $category->published_at !== null;

            $results[] = new SearchResult(
                id: (string) $category->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $category->title,
                url: route('admin.faq.categories.edit', $category->getKey(), absolute: false),
                subtitle: $category->slug,
                badge: $published ? __('Published') : __('Draft'),
                badgeState: $published ? SearchResult::STATE_OK : null,
                exact: $category->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
