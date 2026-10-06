<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin\Concerns;

use BackedEnum;
use Illuminate\Http\Request;
use Konventix\Gallery\Data\GalleryImageRowData;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Providers\GalleryServiceProvider;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Keeps Gallery's console to the brands this console user may see that run
 * Gallery (ADR-0029, #163, #420). Every row is found through a Query narrowed
 * to the console scope — the capability is checked first, by the Query, so a
 * person without it is told 403 before any 404 — and the row's brand is then
 * held to the module gate here. A row outside the scope answers 404, never
 * 403 (no existence leak); a visible brand with Gallery off answers the
 * console's "module not enabled" page.
 */
trait ScopesToOperator
{
    /**
     * The page's capability, asked before the request body or the module is
     * looked at: a person without it gets 403 where the gate used to answer.
     * The empty brand list reads nothing; the call *is* the check.
     */
    private function requireManageGalleries(ActionDispatcher $dispatcher): void
    {
        $dispatcher->query(GalleriesQuery::class, []);
    }

    private function findGallery(ActionDispatcher $dispatcher, string $gallery): Gallery
    {
        /** @var Gallery|null $model */
        $model = $dispatcher->query(GalleriesQuery::class, app(ConsoleScope::class)->brandIds())->find($gallery);

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    /**
     * A gallery's images in grid order, every processing state.
     *
     * @return list<GalleryImageRowData>
     */
    private function imageRowsOf(ActionDispatcher $dispatcher, Gallery $gallery): array
    {
        return array_values($dispatcher->query(GalleryImagesQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('gallery_id', $gallery->id)
            ->orderBy('sort_key')
            ->orderBy('id')
            ->get()
            ->map(static fn (GalleryImage $image): GalleryImageRowData => GalleryImageRowData::ofModel($image))
            ->all());
    }

    private function ensureOperatorOwns(string $brandId): void
    {
        if (in_array($brandId, $this->operatorBrandIds(), true)) {
            return;
        }

        // A brand this console user may see, with the module off: say so
        // (#420). Any other brand stays a plain 404 — no existence leak.
        throw_if(app(ConsoleScope::class)->allows($brandId), new ModuleInactiveInConsole(GalleryServiceProvider::moduleName()));

        abort(404);
    }

    /**
     * The brands this console user may see that have `gallery` on, asked per
     * brand through `isActiveForBrand()`, which never touches the ambient
     * brand. Asked afresh on every call and never kept on `$this`: a
     * controller can outlive its request under Octane.
     *
     * @return list<string>
     */
    private function operatorBrandIds(): array
    {
        $gate = app(ModuleGate::class);

        return array_values(array_filter(
            app(ConsoleScope::class)->brandIds(),
            static fn (string $brandId): bool => $gate->isActiveForBrand(GalleryServiceProvider::moduleName(), $brandId),
        ));
    }

    /**
     * A page's affordance for a capability the module does not own
     * (moderation): asked of the `Actor`, never the Gate.
     */
    private function holds(Request $request, BackedEnum $capability): bool
    {
        $user = $request->user();

        return $user !== null && Actor::fromPrincipal($user)->can($capability);
    }
}
