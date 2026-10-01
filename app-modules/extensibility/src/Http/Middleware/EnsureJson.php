<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API speaks JSON only: a client that refuses it gets 406.
 */
final class EnsureJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $accept = (string) $request->header('Accept', '*/*');

        if (! str_contains($accept, 'json') && ! str_contains($accept, '*/*')) {
            throw new ApiProblem(406, 'not_acceptable', 'This API answers application/json only.');
        }

        return $next($request);
    }
}
