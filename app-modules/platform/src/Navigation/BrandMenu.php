<?php

declare(strict_types=1);

namespace Konventix\Platform\Navigation;

use Illuminate\Support\Collection;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Data\BrandMenuEntryData;
use Konventix\Platform\Enums\BrandMenuItemKind;
use Konventix\Platform\Enums\PageVisibility;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Pages\PageAccess;

/**
 * The brand's own topbar entries, resolved for one viewer: what the shared
 * `brandMenu` prop carries, rendered after the module entries `nav` holds.
 *
 * The brand's full entry list — every row, with what each page entry needs
 * to decide visibility — is cached per brand and locale in `BrandCache`
 * (0.24.0 §4a) as plain arrays; a menu, page or brand write bumps it
 * (`InvalidateBrandCache`). The per-viewer part runs after the cache, on
 * every request: a page entry whose page is unpublished or not readable by
 * this viewer is dropped, and a parent left with no children is dropped
 * with it — so the shell never renders a heading over nothing, and never
 * learns the visibility rule.
 *
 * Stateless — a plain container resolution; the per-request memo lives in
 * `PageAccess`.
 *
 * @phpstan-type CachedPage array{title: string, slug: string, published: bool, visibility: string}
 * @phpstan-type CachedEntry array{kind: string, label: string|null, url: string|null, newTab: bool, page: CachedPage|null, children: array<int, array{kind: string, label: string|null, url: string|null, newTab: bool, page: CachedPage|null, children: array<int, mixed>}>}
 */
final class BrandMenu
{
    public function __construct(
        private readonly PageAccess $access,
        private readonly BrandCache $cache,
    ) {}

    /**
     * @return array<int, BrandMenuEntryData>
     */
    public function forViewer(Brand $brand, ?string $viewerId): array
    {
        $brandId = (string) $brand->getKey();

        /** @var array<int, CachedEntry> $entries */
        $entries = $this->cache->remember(
            $brandId,
            'menu:'.app()->getLocale(),
            fn (): array => $this->entries($brandId),
        );

        return array_values(array_filter(array_map(
            fn (array $entry): ?BrandMenuEntryData => $this->entry($entry, $brandId, $viewerId),
            $entries,
        )));
    }

    /**
     * Every row of the brand's menu as plain arrays, roots in display order
     * with their children under them — one eager query for the rows and
     * their pages. Read for the brand the cache key names, not the ambient
     * `BrandContext`: the two agree on a brand request, but a caller asking
     * for another brand must not cache the current one's menu under it.
     *
     * @return array<int, CachedEntry>
     */
    private function entries(string $brandId): array
    {
        $items = BrandMenuItem::withoutBrandScope()
            ->forBrand($brandId)
            ->with(['page' => static fn ($query) => $query->withoutGlobalScope(BrandScope::class)->forBrand($brandId)])
            ->inDisplayOrder()
            ->get();

        $children = $items->whereNotNull('parent_id')->groupBy('parent_id');

        return $items
            ->whereNull('parent_id')
            ->map(fn (BrandMenuItem $item): array => $this->row($item, $children->get($item->getKey(), collect())))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, BrandMenuItem>  $children
     * @return CachedEntry
     */
    private function row(BrandMenuItem $item, Collection $children): array
    {
        $page = $item->page;

        return [
            'kind' => $item->kind->value,
            'label' => $item->label,
            'url' => $item->url,
            'newTab' => (bool) $item->opens_in_new_tab,
            'page' => $page === null ? null : [
                'title' => $page->title,
                'slug' => $page->slug,
                'published' => $page->published_at !== null,
                'visibility' => $page->visibility->value,
            ],
            'children' => $children
                ->map(fn (BrandMenuItem $child): array => $this->row($child, collect()))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  CachedEntry  $entry
     */
    private function entry(array $entry, string $brandId, ?string $viewerId): ?BrandMenuEntryData
    {
        return match (BrandMenuItemKind::from($entry['kind'])) {
            BrandMenuItemKind::Page => $this->pageEntry($entry, $brandId, $viewerId),
            BrandMenuItemKind::Url => $this->urlEntry($entry),
            BrandMenuItemKind::Parent => $this->parentEntry($entry, $brandId, $viewerId),
        };
    }

    /**
     * @param  CachedEntry  $entry
     */
    private function pageEntry(array $entry, string $brandId, ?string $viewerId): ?BrandMenuEntryData
    {
        $page = $entry['page'];

        if ($page === null || ! $page['published']
            || ! $this->access->allowsVisibility(PageVisibility::from($page['visibility']), $brandId, $viewerId)) {
            return null;
        }

        return new BrandMenuEntryData(
            label: $entry['label'] ?? $page['title'],
            url: $page['slug'] === 'home' ? '/' : '/pages/'.$page['slug'],
            external: false,
            newTab: false,
            children: [],
        );
    }

    /**
     * @param  CachedEntry  $entry
     */
    private function urlEntry(array $entry): ?BrandMenuEntryData
    {
        if ($entry['url'] === null || $entry['label'] === null) {
            return null;
        }

        return new BrandMenuEntryData(
            label: $entry['label'],
            url: $entry['url'],
            // A root-relative path is one of this site's own pages and an
            // Inertia visit; anything else leaves the site and gets a plain
            // anchor, the same distinction `NavigationItem::$external` draws.
            external: ! str_starts_with($entry['url'], '/'),
            newTab: $entry['newTab'],
            children: [],
        );
    }

    /**
     * @param  CachedEntry  $entry
     */
    private function parentEntry(array $entry, string $brandId, ?string $viewerId): ?BrandMenuEntryData
    {
        $resolved = [];

        foreach ($entry['children'] as $child) {
            // A parent under a parent is never rendered: the menu is two
            // levels deep.
            $resolvedChild = $child['kind'] === BrandMenuItemKind::Parent->value
                ? null
                : $this->entry($child, $brandId, $viewerId);

            if ($resolvedChild !== null) {
                $resolved[] = $resolvedChild;
            }
        }

        if ($resolved === [] || $entry['label'] === null) {
            return null;
        }

        return new BrandMenuEntryData(
            label: $entry['label'],
            url: null,
            external: false,
            newTab: false,
            children: $resolved,
        );
    }
}
