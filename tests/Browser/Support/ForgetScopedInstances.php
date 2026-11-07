<?php

declare(strict_types=1);

namespace Tests\Browser\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request the browser makes a fresh set of scoped instances, as
 * the web server does in production (and `TestCase::call()` does for the
 * HTTP-level tests). pest-plugin-browser answers the browser's requests
 * inside the test's own process and application, one after the other, so
 * without this the brand context, request memo and Inertia's SSR state of
 * the previous page would leak into the next one.
 */
final class ForgetScopedInstances
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->forgetScopedInstances();

        return $next($request);
    }
}
