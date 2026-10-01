<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\OperatorSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * The operator's API switch: off answers 403 `api_disabled` to every token.
 */
final class EnsureApiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $operator = app(OperatorContext::class)->current();

        if ($operator === null || ! app(OperatorSettings::class)->apiEnabled($operator)) {
            throw new ApiProblem(403, 'api_disabled', 'The operator has switched the API off.');
        }

        return $next($request);
    }
}
