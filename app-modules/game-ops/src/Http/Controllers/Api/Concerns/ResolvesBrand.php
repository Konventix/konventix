<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * The brand of the path (`ResolveApiBrand`, inside the token's console scope)
 * for every GameOps controller of the token API, and the module gate: `/v1` is
 * not Pennant-gated, so every endpoint asks (ADR-0003). A brand with GameOps
 * off answers 403, as the catalogue does.
 */
trait ResolvesBrand
{
    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        abort_unless(app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }
}
