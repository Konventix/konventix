<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Sponsoring\Providers\SponsoringServiceProvider;
use Konventix\Sponsoring\Support\SponsoringRows;

/**
 * What the token API's Sponsoring controllers share, and only lookups: the
 * brand of the path (`ResolveApiBrand`, inside the token's scope), the module
 * gate, and the rows below it through the same finders as the console
 * (`SponsoringRows`).
 *
 * A row outside the brand answers 404, a brand with Sponsoring off 403 (the
 * write Actions refuse it alike). The capability checks are the finder
 * Queries' and the Actions', never this trait's (ADR-0073).
 */
trait ResolvesSponsoringRows
{
    private function brandId(Request $request): string
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // `/v1` routes are not Pennant-gated: every endpoint asks (ADR-0003).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(SponsoringServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return (string) $brand->getKey();
    }

    private function rows(ActionDispatcher $dispatcher): SponsoringRows
    {
        return new SponsoringRows($dispatcher);
    }
}
