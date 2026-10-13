<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `lean` group's brand resolution (0.24.2 A1): host → brand through the
 * cached host map and nothing else. `ResolveBrand` also names the session
 * cookie, signs broadcasts and shares the brand identity with the root view;
 * a JSON poll that starts no session needs none of it. Stateless, so safe
 * under Octane. An operator or unknown host is a 404.
 */
final class ResolveBrandLean
{
    public function __construct(
        private readonly BrandContext $context,
        private readonly OperatorContext $operatorContext,
        private readonly BrandHostResolver $hosts,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $brand = $this->hosts->brandForHost($request->getHost());

        abort_if($brand === null, 404);

        $this->operatorContext->forget();
        $this->context->set($brand);

        return $next($request);
    }
}
