<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Problems;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Extensibility\Http\Middleware\ResolveApiHost;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Platform\DryRun\DryRunBlocked;
use Konventix\Platform\ExternalReferences\ExternalReferenceConflict;
use Konventix\Platform\Money\MoneyLimitExceeded;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * RFC 9457 for everything the API host answers — including a route that
 * never matched, which fails before any `/v1` middleware ran, hence the
 * host lookup as the fallback test (RestrictApiHost's memo, which fails
 * open when the database is down).
 */
final class ProblemRenderer
{
    public static function isApiRequest(Request $request): bool
    {
        return $request->attributes->get(ResolveApiHost::ATTRIBUTE) === true
            || RestrictApiHost::isApiHost($request->getHost());
    }

    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! self::isApiRequest($request)) {
            return null;
        }

        [$status, $code, $detail, $errors, $headers] = match (true) {
            $e instanceof ApiProblem => [$e->getStatusCode(), $e->problemCode, $e->getMessage(), $e->errors, $e->getHeaders()],
            // A dry run that reached an effect it cannot simulate (#735).
            $e instanceof DryRunBlocked => [409, 'dry_run_blocked', $e->getMessage(), [], []],
            // A coded refusal from a module that may not name ApiProblem: an HttpException carrying a public `problemCode`, as BatchRunner reads it.
            $e instanceof HttpExceptionInterface && property_exists($e, 'problemCode') && is_string($e->problemCode) => [$e->getStatusCode(), $e->problemCode, $e->getMessage(), [], $e->getHeaders()],
            $e instanceof AuthenticationException => [401, 'invalid_token', 'Missing, unknown, expired or revoked token.', [], ['WWW-Authenticate' => 'Bearer error="invalid_token"']],
            $e instanceof AuthorizationException => [403, 'forbidden', 'This token may not do that.', [], []],
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => [404, 'not_found', 'Not found.', [], []],
            $e instanceof ExternalReferenceConflict => [409, 'external_reference_conflict', $e->getMessage(), [], []],
            // Registration's guarded delete: it may not name ApiProblem, so it throws a plain 409 with this marker message.
            $e instanceof ConflictHttpException && $e->getMessage() === 'in_use' => [409, 'in_use', 'The resource is referenced and cannot be deleted.', [], []],
            $e instanceof ValidationException => [422, 'validation_failed', 'The request is invalid.', $e->errors(), []],
            $e instanceof ThrottleRequestsException => [429, 'rate_limited', 'Too many requests.', [], $e->getHeaders()],
            // Includes ResolveConsoleScope's 'no-role' marker, which is not copy.
            $e instanceof HttpExceptionInterface && $e->getStatusCode() === 403 => [403, 'forbidden', 'This token may not do that.', [], $e->getHeaders()],
            // The framework's 405 text names the route and its methods (#383): fixed copy; `Allow` stays in the headers.
            $e instanceof MethodNotAllowedHttpException => [405, 'http_405', 'Method not allowed.', [], $e->getHeaders()],
            // A 5xx message is internal copy: fixed text outside debug. Other 4xx keep theirs.
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), 'http_'.$e->getStatusCode(), $e->getStatusCode() >= 500 && ! config('app.debug') ? 'Something went wrong.' : $e->getMessage(), [], $e->getHeaders()],
            default => [500, 'internal_error', config('app.debug') ? $e->getMessage() : 'Something went wrong.', [], []],
        };

        foreach (['Limit', 'Remaining'] as $part) {
            if (isset($headers['X-RateLimit-'.$part])) {
                $headers['RateLimit-'.$part] = $headers['X-RateLimit-'.$part];
            }
        }

        if ($status === 429) {
            $headers['RateLimit-Reset'] = (string) ($headers['Retry-After'] ?? 60);
        }

        // #743: a refusal by the money limit carries the numbers behind it.
        $moneyLimit = $e instanceof MoneyLimitExceeded ? $e->status->toArray() : null;

        $body = array_filter([
            'type' => 'https://konventix.de/problems/'.$code,
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
            'errors' => $errors === [] ? null : $errors,
            'moneyLimit' => $moneyLimit,
        ], fn ($value) => $value !== null);

        return new JsonResponse($body, $status, [...$headers, 'Content-Type' => 'application/problem+json']);
    }
}
