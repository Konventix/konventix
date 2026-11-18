<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\ValidatesBlockComposition;
use Konventix\Platform\Data\Blocks\BlockData;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Enums\BrandMenuItemKind;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\StaticPage;

/**
 * Saves a page's fields and block composition (ROADMAP slice 21a). Blocks are
 * validated per type through {@see ValidatesBlockComposition} with the
 * page's brand in context, media references are checked against that brand's
 * library, and usages are diffed so a dropped image stops being referenced
 * (ADR-0035).
 *
 * The "show in menu" shortcut (Task 20) is handled here too: `true` makes
 * sure the brand's menu has a top-level entry for this page, `false` makes
 * sure it has none, `null` leaves the menu alone. Both are idempotent, so
 * saving twice never doubles an entry.
 *
 * Given a brand instead of a page, it creates the page here, in the same
 * transaction as the save and after every guard (#741): a save that is refused
 * leaves no empty draft behind. The token API's `PUT static-pages/{slug}`
 * relies on that, since a client retries a refusal.
 */
final class SaveStaticPage implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;
    use ValidatesBlockComposition;

    public static function capability(): BackedEnum
    {
        return Permission::ManageStaticPages;
    }

    /** Step 5 (R64): the page's brand (a new page's brand) is in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly MediaLibrary $media,
    ) {}

    public function handle(StaticPage|Brand $page, UpdateStaticPageData $data): StaticPage
    {
        if ($page instanceof Brand) {
            $new = new StaticPage;
            $new->brand_id = (string) $page->getKey();
            $page = $new;
        }

        $brand = Brand::query()->findOrFail($page->brand_id);

        // Validation runs with the page's brand in context so the registry's
        // gate answers for that brand, not for the admin host (none).
        $blocks = $this->withinBrand($brand, fn (): array => $this->validateBlocks(
            $this->registry,
            array_values(array_map(fn (BlockData $block): array => $block->toArray(), $data->blocks)),
        ));

        return DB::transaction(function () use ($page, $brand, $data, $blocks): StaticPage {
            $this->guardSlug($brand, $data->slug, $page->getKey());
            $this->guardOwnedMedia($brand, $this->mediaIdsIn($blocks));

            $creating = ! $page->exists;

            $before = $this->mediaIdsIn(array_values($page->blocks?->toArray() ?? []));

            $page->fill([
                'title' => $data->title,
                'slug' => $data->slug,
                'blocks' => $blocks,
                'published_at' => $data->published ? ($page->published_at ?? now()) : null,
                'visibility' => $data->visibility,
                'comments_enabled' => $data->commentsEnabled ?? $page->comments_enabled ?? false,
            ])->save();

            if ($creating) {
                AfterCommit::dispatch(new PlatformActionRecorded('platform.page-created', (string) $page->getKey(), (string) $brand->getKey(), ['slug' => $data->slug]));
            }

            $this->syncUsages($page, $before, $this->mediaIdsIn($blocks));
            $this->syncMenuEntry($page, $data->showInMenu);

            AfterCommit::dispatch(new PlatformActionRecorded('platform.page-saved', (string) $page->getKey(), (string) $page->brand_id, ['slug' => $data->slug, 'published' => $data->published]));

            return $page->refresh();
        });
    }

    private function syncMenuEntry(StaticPage $page, ?bool $showInMenu): void
    {
        if ($showInMenu === null) {
            return;
        }

        // The admin host resolves no brand, so the scope is escaped and the
        // filter is explicit — the same shape UpdateBrandMenu uses.
        $entries = BrandMenuItem::withoutBrandScope()
            ->forBrand($page->brand_id)
            ->where('kind', BrandMenuItemKind::Page)
            ->where('static_page_id', $page->getKey());

        if (! $showInMenu) {
            $entries->delete();

            return;
        }

        if ($entries->exists()) {
            return;
        }

        $position = (int) BrandMenuItem::withoutBrandScope()
            ->forBrand($page->brand_id)
            ->whereNull('parent_id')
            ->max('position');

        $entry = new BrandMenuItem([
            'parent_id' => null,
            'kind' => BrandMenuItemKind::Page,
            'label' => null,
            'static_page_id' => $page->getKey(),
            'url' => null,
            'opens_in_new_tab' => false,
            'position' => $position + 1,
        ]);
        $entry->brand_id = $page->brand_id;
        $entry->save();
    }

    private function guardSlug(Brand $brand, string $slug, ?string $ignorePageId): void
    {
        $taken = StaticPage::withoutBrandScope()
            ->where('brand_id', $brand->getKey())
            ->where('slug', $slug)
            ->when($ignorePageId !== null, fn ($query) => $query->whereKeyNot($ignorePageId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['slug' => __('This brand already has a page with that slug.')]);
        }
    }

    /** @param list<string> $ids */
    private function guardOwnedMedia(Brand $brand, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $owned = MediaItem::withoutBrandScope()->whereIn('id', $ids)->where('brand_id', $brand->getKey())->pluck('id')->all();

        if (array_diff($ids, $owned) !== []) {
            throw ValidationException::withMessages(['blocks' => __('A block references a file that belongs to a different brand.')]);
        }
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private function syncUsages(StaticPage $page, array $before, array $after): void
    {
        foreach (array_diff($before, $after) as $released) {
            $this->media->releaseUsage($released, 'platform', 'static_page', $page->getKey());
        }

        foreach (array_diff($after, $before) as $used) {
            $this->media->recordUsage($used, 'platform', 'static_page', $page->getKey());
        }
    }
}
