<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\CreateBrand;
use Konventix\Platform\Actions\UpdateBrand;
use Konventix\Platform\Actions\UpdateBrandFeatures;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformBrandActivationData;
use Konventix\Platform\Data\Api\PlatformBrandData;
use Konventix\Platform\Data\Api\PlatformBrandFeaturesInput;
use Konventix\Platform\Data\Api\PlatformBrandModulesInput;
use Konventix\Platform\Data\BrandData;
use Konventix\Platform\Data\UpdateBrandData;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Queries\BrandsQuery;

/**
 * Brands through the token API: the list and the read (`platform.view-brands`)
 * and, from #741, the console's brand page over the same Query and Actions:
 * create, replace the form, switch modules and brand features
 * (`platform.manage-brands`, `platform.manage-module-activation`; both
 * operator-only). A brand outside the token's scope is a 404.
 *
 * Switching a module off hides its routes, navigation and UI for the brand
 * (the data stays), and a changed host changes where the brand answers: one
 * call can take a shop offline. The console warns of the first in words and
 * refuses neither, and neither does this; the MCP tools say so and are marked
 * destructive.
 */
final class BrandController
{
    #[Endpoint(summary: 'List the brands the token may see')]
    #[Returns(list: true, data: PlatformBrandData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(BrandsQuery::class)->with('domains')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Brand $brand): array => PlatformBrandData::ofModel($brand)->toArray());
    }

    #[Endpoint(summary: 'Show one brand')]
    #[Returns(data: PlatformBrandData::class)]
    public function show(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json(['data' => PlatformBrandData::ofModel($this->brand($request, $dispatcher))->toArray()]);
    }

    #[Endpoint(summary: 'Create a brand with its hosts', errors: ['validation_failed'], request: BrandData::class)]
    #[Returns(data: PlatformBrandData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, OperatorContext $context): JsonResponse
    {
        $input = BrandData::validateAndCreate($request->all());

        $brand = $dispatcher->dispatch(CreateBrand::class, $context->current() ?? abort(404), $input);

        return response()->json(['data' => PlatformBrandData::ofModel($brand->load('domains'))->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a brand\'s name, slug, currency, hosts, marks and locale', errors: ['validation_failed'], request: UpdateBrandData::class)]
    #[Returns(data: PlatformBrandData::class)]
    public function update(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request, $dispatcher);
        $input = UpdateBrandData::validateAndCreate($request->all());

        $brand = $dispatcher->dispatch(UpdateBrand::class, $brand, $input);

        return response()->json(['data' => PlatformBrandData::ofModel($brand->load('domains'))->toArray()]);
    }

    #[Endpoint(summary: 'Show which modules and brand features a brand has switched on')]
    #[Returns(data: PlatformBrandActivationData::class)]
    public function activation(Request $request, ActionDispatcher $dispatcher, ModuleGate $gate, BrandFeatureRegistry $features): JsonResponse
    {
        return response()->json(['data' => PlatformBrandActivationData::ofBrand($this->brand($request, $dispatcher), $gate, $features)->toArray()]);
    }

    #[Endpoint(summary: 'Switch modules on or off for a brand', errors: ['validation_failed'], request: PlatformBrandModulesInput::class)]
    #[Returns(data: PlatformBrandActivationData::class)]
    public function setModules(Request $request, ActionDispatcher $dispatcher, ModuleGate $gate, BrandFeatureRegistry $features): JsonResponse
    {
        $brand = $this->brand($request, $dispatcher);
        // 403 before the body is read, as in the console.
        $dispatcher->assertAllowed(UpdateBrandModules::class, $brand);
        $input = PlatformBrandModulesInput::validateAndCreate($request->all());

        $dispatcher->dispatch(UpdateBrandModules::class, $brand, array_map(fn (mixed $active): bool => (bool) $active, $input->modules));

        return response()->json(['data' => PlatformBrandActivationData::ofBrand($brand, $gate, $features)->toArray()]);
    }

    #[Endpoint(summary: 'Switch brand features on or off for a brand', errors: ['validation_failed'], request: PlatformBrandFeaturesInput::class)]
    #[Returns(data: PlatformBrandActivationData::class)]
    public function setFeatures(Request $request, ActionDispatcher $dispatcher, ModuleGate $gate, BrandFeatureRegistry $features): JsonResponse
    {
        $brand = $this->brand($request, $dispatcher);
        $dispatcher->assertAllowed(UpdateBrandFeatures::class, $brand);
        $input = PlatformBrandFeaturesInput::validateAndCreate($request->all());

        $dispatcher->dispatch(UpdateBrandFeatures::class, $brand, array_map(fn (mixed $active): bool => (bool) $active, $input->features));

        return response()->json(['data' => PlatformBrandActivationData::ofBrand($brand, $gate, $features)->toArray()]);
    }

    /** The brand of the path, re-found through the same Query as the console (scope and `platform.view-brands`). */
    private function brand(Request $request, ActionDispatcher $dispatcher): Brand
    {
        return $dispatcher->query(BrandsQuery::class)->with('domains')
            ->whereKey($request->attributes->get('brand')->getKey())->firstOrFail();
    }
}
