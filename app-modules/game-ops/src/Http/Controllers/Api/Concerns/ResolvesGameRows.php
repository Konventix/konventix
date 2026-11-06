<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Queries\GamesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * What the token API's GameOps controller shares, and only lookups: the brand
 * of the path (`ResolveApiBrand`, inside the token's console scope), the module
 * gate, and a game of that brand through the console's own finder (`GamesQuery`).
 *
 * A game of another brand answers 404, a brand with GameOps off 403 (the write
 * Actions refuse it alike). The capability checks are the Query's and the
 * Actions', never this trait's (ADR-0073).
 */
trait ResolvesGameRows
{
    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // `/v1` is not Pennant-gated: every endpoint asks (ADR-0003).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }

    private function game(Request $request, ActionDispatcher $dispatcher, string $game): Game
    {
        $brandId = (string) $this->brand($request)->getKey();
        abort_unless(Str::isUlid($game), 404);

        /** @var Game|null $model */
        $model = $dispatcher->query(GamesQuery::class, [$brandId])->find($game);

        abort_if($model === null, 404);

        return $model;
    }
}
