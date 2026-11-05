<?php

declare(strict_types=1);

namespace Konventix\Faq\Search;

use Konventix\Faq\Enums\FaqVisibility;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Queries\FaqEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Search\Snippet;

/**
 * FAQ questions in the console search (#677, D-SRC-09): the question, read
 * through the `FaqEntriesQuery` behind the entry editor
 * (`faq.manage-entries`), so every hit opens. The console has no entry search
 * of its own; the public help page searches question and answer, and the
 * answer is long text that waits for the full-text slice. A hit shows the
 * question, its category and whether it is public or for members, and whether
 * it is published. A question belongs to a brand, not an event, so an event
 * pick leaves it unchanged.
 */
final class FaqEntrySearchSource implements SearchSource
{
    public function module(): string
    {
        return 'faq';
    }

    public function type(): string
    {
        return 'faq-entry';
    }

    public function query(): string
    {
        return FaqEntriesQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new FaqEntry)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(FaqEntriesQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.question"],
            fullText: ["{$table}.question", "{$table}.answer"],
        )
            ->orderBy("{$table}.question")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // One read for the page, not one per row.
        $categories = FaqCategory::withoutBrandScope()
            ->whereIn('id', $rows->pluck('category_id')->unique()->values()->all())
            ->pluck('title', 'id');

        $label = __('Questions');

        $results = [];

        foreach ($rows as $entry) {
            $published = $entry->isPublished();

            $results[] = new SearchResult(
                id: (string) $entry->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $entry->question,
                url: route('admin.faq.entries.edit', $entry->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([
                    $categories[$entry->category_id] ?? null,
                    $entry->visibility === FaqVisibility::Members ? __('Members only') : null,
                ])),
                badge: $published ? __('Published') : __('Draft'),
                badgeState: $published ? SearchResult::STATE_OK : null,
                snippet: Snippet::around($entry->answer, $request->term),
                exact: $entry->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
