<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Queries\OperatorQuery;

final class OperatorController
{
    public function __invoke(ActionDispatcher $dispatcher): JsonResponse
    {
        $operator = $dispatcher->query(OperatorQuery::class)->firstOrFail();

        return response()->json(['data' => [
            'id' => $operator->getKey(),
            'name' => $operator->name,
            // Currency lives on the brand; the operator reports its first brand's.
            'currency' => Brand::query()->where('operator_id', $operator->getKey())->orderBy('slug')->value('currency') ?? 'EUR',
            'smallBusinessScheme' => (bool) $operator->small_business_scheme,
            'apiEnabled' => (bool) $operator->api_enabled,
        ]]);
    }
}
