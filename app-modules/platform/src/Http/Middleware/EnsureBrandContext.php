<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Brands\BrandContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-0080: a route that only makes sense on a brand's own host — the shop
 * and the cart once they stopped being a per-brand feature — names this
 * alias, `ensure-brand`. It does the one thing `ensure-feature` did for
 * them besides reading a flag: refuse a request no brand was resolved for
 * (the admin host, the operator host), with the 404 the feature gate gave.
 */
final class EnsureBrandContext
{
    public function __construct(private readonly BrandContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->context->hasBrand(), 404);

        return $next($request);
    }
}
