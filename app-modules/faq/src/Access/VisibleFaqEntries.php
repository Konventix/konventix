<?php

declare(strict_types=1);

namespace Konventix\Faq\Access;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Faq\Enums\FaqVisibility;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;

/**
 * D-FAQ-04 in one place: the page, the search and the support hint all ask
 * this, so they cannot disagree. `members` is every signed-in person on the
 * brand's host (the `GalleryAccess` rule: signing in on a brand host is what
 * makes one its member). The brand is the request's (`BrandScope`).
 */
final class VisibleFaqEntries
{
    /**
     * @return Builder<FaqEntry>
     */
    public function query(?string $viewerId): Builder
    {
        return FaqEntry::query()
            ->whereNotNull('faq_entries.published_at')
            ->whereHas('category', fn (Builder $category) => $category->whereNotNull('published_at'))
            ->when($viewerId === null, fn (Builder $entries) => $entries->where('faq_entries.visibility', FaqVisibility::Public->value));
    }

    /**
     * @return Builder<FaqCategory>
     */
    public function categories(): Builder
    {
        return FaqCategory::query()->whereNotNull('faq_categories.published_at');
    }

    public function hasAny(?string $viewerId): bool
    {
        return $this->query($viewerId)->exists();
    }
}
