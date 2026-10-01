<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Queries\BrandsQuery;

final class BrandController
{
    #[Endpoint(summary: 'List the brands the token may see')]
    #[Returns(list: true, shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'domains' => 'string[]'])]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(BrandsQuery::class)->with('domains')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Brand $brand): array => self::map($brand));
    }

    #[Endpoint(summary: 'Show one brand')]
    #[Returns(shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'domains' => 'string[]'])]
    public function show(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $dispatcher->query(BrandsQuery::class)->with('domains')
            ->whereKey($request->attributes->get('brand')->getKey())->firstOrFail();

        return response()->json(['data' => self::map($brand)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(Brand $brand): array
    {
        return [
            'id' => $brand->getKey(),
            'slug' => $brand->slug,
            'name' => $brand->name,
            'domains' => $brand->domains->pluck('host')->values()->all(),
        ];
    }
}
