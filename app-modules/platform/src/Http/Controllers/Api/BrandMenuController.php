<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\UpdateBrandMenu;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformMenuData;
use Konventix\Platform\Data\BrandMenuData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Queries\BrandMenuQuery;

/**
 * A brand's topbar menu, read and replaced as a whole (#741), over the
 * console's `BrandMenuQuery` and `UpdateBrandMenu`: the Action checks every
 * destination against the same whitelist the console uses, so a `javascript:`
 * target a visitor would click is refused. The brand is the route's.
 */
final class BrandMenuController
{
    #[Endpoint(summary: 'Show a brand\'s menu in display order')]
    #[Returns(data: PlatformMenuData::class)]
    public function show(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');

        $items = $dispatcher->query(BrandMenuQuery::class)->forBrand((string) $brand->getKey())->inDisplayOrder()->get();

        return response()->json(['data' => PlatformMenuData::ofModels($items)->toArray()]);
    }

    #[Endpoint(summary: 'Replace a brand\'s whole menu', errors: ['validation_failed'], request: BrandMenuData::class)]
    #[Returns(data: PlatformMenuData::class)]
    public function update(Request $request, ActionDispatcher $dispatcher, OperatorContext $context): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $input = BrandMenuData::validateAndCreate([...$request->all(), 'brandId' => (string) $brand->getKey()]);

        $saved = $dispatcher->dispatch(UpdateBrandMenu::class, $context->current() ?? abort(404), $input);

        return response()->json(['data' => PlatformMenuData::ofModels($saved)->toArray()]);
    }
}
