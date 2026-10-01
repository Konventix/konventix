<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Imports\ImportContext;
use Symfony\Component\HttpFoundation\Response;

final class ImportRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        app(ImportContext::class)->activate();

        return $next($request);
    }
}
