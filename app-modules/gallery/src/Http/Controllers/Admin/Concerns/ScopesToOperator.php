<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin\Concerns;

use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Providers\GalleryServiceProvider;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Keeps Gallery's console to the brands this console user may see
 * (ADR-0029, #163) that run Gallery. A copy of Sponsoring's concern, not an
 * import: a module never uses another module's non-event class (ADR-0004).
 *
 * Every console query here escapes `BrandScope`, which hardens to zero rows
 * on the admin host — so nothing else stops a console account of operator Y
 * that knows a gallery ULID of operator X. A row outside the scope answers
 * **404, never 403**; the capability check stays first in every method.
 *
 * It is also the console's module gate (ADR-0003): the admin host resolves
 * no brand, so `ensure-module:gallery` cannot be route middleware; a brand
 * with `gallery` off counts as a stranger's.
 */
trait ScopesToOperator
{
    private function findGallery(string $gallery): Gallery
    {
        /** @var Gallery|null $model */
        $model = Gallery::withoutBrandScope()->find($gallery);

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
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
}
