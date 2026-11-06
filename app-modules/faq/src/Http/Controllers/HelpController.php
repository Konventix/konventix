<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Faq\Data\FaqCategoryPublicData;
use Konventix\Faq\Data\FaqEntryPublicData;
use Konventix\Faq\Http\Controllers\Concerns\ReadsAsViewer;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Queries\ViewableFaqCategoriesQuery;
use Konventix\Faq\Queries\ViewableFaqEntriesQuery;
use Konventix\Faq\Support\FaqMarkdown;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\GuestPageCache;
use Konventix\Platform\Search\LikeTerm;

/**
 * The public help page (`/help`): every published question the reader may see,
 * grouped by category, answers server-rendered so it works without JavaScript.
 * A question a reader may not see is not in the props, the HTML or the search
 * (D-FAQ-04): every read goes through the viewable Queries.
 */
final class HelpController
{
    use ReadsAsViewer;

    public function index(Request $request, ActionDispatcher $dispatcher, FaqMarkdown $markdown): Response
    {
        $term = LikeTerm::clean((string) $request->query('q', ''));
        $reader = $this->reader($request, $dispatcher);
        $brandId = (string) app(BrandContext::class)->id();

        // The reorder Actions take no slug lock, so positions can repeat: the id keeps the order stable.
        $entries = $reader->query(ViewableFaqEntriesQuery::class)
            ->when($term !== '', fn (Builder $query) => LikeTerm::contains($query, $term, ['question', 'answer']))
            ->orderBy('position')->orderBy('id')
            ->get()
            ->groupBy('category_id');

        $categories = $reader->query(ViewableFaqCategoriesQuery::class)
            ->whereIn('id', $entries->keys()->all())
            ->orderBy('position')->orderBy('id')
            ->get();

        // A search is never stored in the guest page cache.
        if ($term !== '') {
            GuestPageCache::doNotCache($request);
        }

        return Inertia::render('faq/Index', [
            'categories' => $categories->map(fn (FaqCategory $category): FaqCategoryPublicData => FaqCategoryPublicData::ofCategory(
                $category,
                array_values(($entries[$category->id] ?? collect())
                    ->map(fn (FaqEntry $entry): FaqEntryPublicData => FaqEntryPublicData::ofEntry($entry, $markdown->toHtml($entry->answer, $brandId)))
                    ->all()),
            ))->values()->all(),
            'query' => $term,
        ]);
    }
}
