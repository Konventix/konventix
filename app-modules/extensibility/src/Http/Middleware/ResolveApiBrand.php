<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes with a `{brand}` slug run in that brand: resolved within the
 * operator, inside the token's console scope, else 404 (a brand the token
 * may not see does not exist for it).
 */
final class ResolveApiBrand
{
    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('brand');

        if ($slug === null) {
            return $next($request);
        }

        $operator = app(OperatorContext::class)->current();
        $scope = app(ConsoleScope::class);
        $brand = Brand::query()->where('operator_id', $operator?->getKey())->where('slug', $slug)->first();

        if ($brand === null || ! $scope->allows($brand->getKey())) {
            throw new ApiProblem(404, 'not_found', 'No such brand.');
        }

        app(BrandContext::class)->set($brand);
        $request->attributes->set('brand', $brand);
        $request->route()?->forgetParameter('brand');

        return $next($request);
    }
}
