<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `?dryRun=true` runs a route that opted in (`->defaults('dryRunSafe', true)`)
 * inside a transaction that is always rolled back (spec §4.5). The rollback
 * also discards every afterCommit dispatch and external reference.
 *
 * The flag is read from the request input, so `dryRun` may be sent in the
 * query string or in the JSON body (the migration wrapper's grant-imported
 * sends it in the body); the OpenAPI description says so.
 */
final class DryRun
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->boolean('dryRun')) {
            return $next($request);
        }

        if (! ($request->route()?->defaults['dryRunSafe'] ?? false)) {
            throw new ApiProblem(400, 'dry_run_unsupported', 'This endpoint cannot run dry.');
        }

        DB::beginTransaction();

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            // Rendered here so the error answer carries the header too.
            report($e);
            $response = app(ExceptionHandler::class)->render($request, $e);
        } finally {
            DB::rollBack();
        }

        $response->headers->set('Konventix-Dry-Run', 'true');

        return $response;
    }
}
