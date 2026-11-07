<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Validation\ValidationException;
use Konventix\Extensibility\Events\McpPersonalDataRead;
use Konventix\Extensibility\Events\McpToolCalled;
use Konventix\Extensibility\Http\Middleware\AuthenticateMcpToken;
use Konventix\Extensibility\Http\Middleware\ResolveApiHost;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Extensibility\Metrics\ExtensibilityMetrics;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\DryRun\DryRunBlocked;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\Metrics;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Runs the `/v1` endpoint a tool stands for, as the person who approved the
 * client (D-MCP-01, D-MCP-04, ADR-0096).
 *
 * The tool has no authorization, validation or business logic of its own: it
 * builds the request the endpoint would have received and sends it through
 * the endpoint's own route, with its own controller, Data classes and
 * `ActionDispatcher` calls. Only the middleware differs from the token API —
 * the `mcp-v1` group replaces `api-v1`, authenticating the person (the
 * `mcp` guard) rather than an `ApiToken` and resolving the console scope for
 * them. The route's own middleware (`api-import`, ...) still applies.
 * An endpoint's Action therefore refuses the person exactly what it would
 * refuse them in the console, and a tool cannot be written that skips it.
 *
 * Failures come back as tool errors (`isError`) carrying a code and the
 * validation messages; never a stack trace, an exception message of unknown
 * origin, or HTML.
 */
final class EndpointCaller
{
    /** Longest answer handed to a client; a list is paged, so this is a guard, not a limit people meet. */
    private const int MAX_BYTES = 400_000;

    public function __construct(private readonly Router $router) {}

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function call(McpToolSpec $spec, EndpointDescription $description, array $arguments, McpPrincipal $principal, Request $outer): ToolOutcome
    {
        $limit = (int) config('extensibility.mcp.tool_calls_per_minute');
        $key = 'mcp-tool:'.$principal->userId().':'.$principal->clientId;

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return new ToolOutcome(true, $this->error('rate_limited', 'Too many tool calls. Try again in '.RateLimiter::availableIn($key).' seconds.'), 'rate_limited');
        }

        RateLimiter::hit($key, 60);

        try {
            $outcome = $this->run($spec, $description, $arguments, $principal, $outer);
        } catch (Throwable $e) {
            $outcome = $this->fromThrowable($e);
        }

        if (strtoupper($description->method) !== 'GET') {
            event(new McpToolCalled($principal->userId(), $spec->name, $outcome->status, $outcome->dryRun, $outcome->brandId));
        } elseif ($spec->personalData) {
            // A read of people's data (review item 6): who asked, through which client, not what came back.
            event(new McpPersonalDataRead($principal->userId(), $spec->name, $outcome->brandId));
        }

        app(Metrics::class)->increment('extensibility_mcp_tool_calls_total', ['outcome' => ExtensibilityMetrics::toolOutcome($outcome->status)]);

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function run(McpToolSpec $spec, EndpointDescription $description, array $arguments, McpPrincipal $principal, Request $outer): ToolOutcome
    {
        $route = Routes::getRoutes()->getByName($spec->route);

        if (! $route instanceof Route) {
            return new ToolOutcome(true, $this->error('internal_error', 'This tool is not available.'), 'internal_error');
        }

        $unknown = array_diff(array_keys($arguments), array_keys($description->where));

        if ($unknown !== []) {
            return new ToolOutcome(true, $this->error('validation_failed', 'Unknown argument(s): '.implode(', ', array_map(strval(...), $unknown)).'.'), 'validation_failed');
        }

        $path = [];
        $query = [];
        $body = [];
        $headers = [];

        foreach ($description->where as $name => $in) {
            if (! array_key_exists($name, $arguments)) {
                continue;
            }

            match ($in) {
                'path' => $path[$name] = $arguments[$name],
                'query' => $query[$name] = $arguments[$name],
                'dryRun' => $query['dryRun'] = filter_var($arguments[$name], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
                'header' => $headers['HTTP_IDEMPOTENCY_KEY'] = (string) $arguments[$name],
                default => $body[$name] = $arguments[$name],
            };
        }

        foreach ($description->mirrored as $name) {
            if (array_key_exists($name, $path)) {
                $body[$name] = $path[$name];
            }
        }

        $uri = $this->uri($route, $path);

        if ($uri === null) {
            return new ToolOutcome(true, $this->error('validation_failed', 'A path argument is missing or contains characters that are not allowed.'), 'validation_failed');
        }

        $method = strtoupper($description->method);
        $json = $description->bodyAsWhole ? json_encode($body['body'] ?? null) : json_encode((object) $body);

        // The query goes in the URI: for a POST, `Request::create`'s parameters are the body, not the query.
        $queryString = http_build_query(array_map(static fn (mixed $v): mixed => is_bool($v) ? ($v ? '1' : '0') : $v, $query));

        $sub = Request::create(
            $uri.($queryString === '' ? '' : '?'.$queryString),
            $method,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_HOST' => $outer->getHost(),
                'HTTPS' => 'on',
                'REMOTE_ADDR' => $outer->ip() ?? '127.0.0.1',
            ] + $headers,
            in_array($method, ['GET', 'DELETE'], true) ? null : (string) $json,
        );
        $sub->attributes->set(AuthenticateMcpToken::PRINCIPAL, $principal);
        // ProblemRenderer answers RFC 9457 JSON (never an HTML or Inertia page) for a request marked as API.
        $sub->attributes->set(ResolveApiHost::ATTRIBUTE, true);

        $bound = clone $route;
        $bound->bind($sub);

        // The URL can only mean this route: refuse if the substituted path matched another or decoded differently.
        foreach ($path as $name => $value) {
            $boundValue = $bound->parameter($name);

            if (! is_string($boundValue) || $boundValue !== (string) $value) {
                return new ToolOutcome(true, $this->error('validation_failed', "Argument [{$name}] is not valid."), 'validation_failed');
            }
        }

        $sub->setRouteResolver(static fn (): Route => $bound);

        $middleware = $this->router->resolveMiddleware(
            ['mcp-v1', ...array_values(array_filter($bound->gatherMiddleware(), static fn (mixed $m): bool => $m !== 'api-v1'))],
            $bound->excludedMiddleware(),
        );

        $app = app();
        $previous = $app->make('request');
        $app->instance('request', $sub);

        try {
            $response = (new Pipeline($app))
                ->send($sub)
                ->through($middleware)
                ->then(fn (Request $request): Response => $this->router->prepareResponse($request, $bound->run()));
        } catch (Throwable $e) {
            return $this->fromThrowable($e);
        } finally {
            $app->instance('request', $previous);
        }

        $brand = $sub->attributes->get('brand');
        $outcome = $this->fromResponse($response);

        return new ToolOutcome($outcome->isError, $outcome->text, $outcome->status, $brand instanceof Brand ? (string) $brand->getKey() : null, $response->headers->get('Konventix-Dry-Run') === 'true');
    }

    /**
     * @param  array<string, mixed>  $path
     */
    private function uri(Route $route, array $path): ?string
    {
        $uri = $route->uri();

        foreach ($route->parameterNames() as $name) {
            $value = $path[$name] ?? null;

            // Slugs, ULIDs, names: nothing that could add a segment, a query or an escape.
            if (! is_string($value) || preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $value) !== 1 || $value === '.' || $value === '..') {
                if (str_contains($uri, '{'.$name.'?}')) {
                    $uri = str_replace('/{'.$name.'?}', '', $uri);

                    continue;
                }

                return null;
            }

            $uri = str_replace(['{'.$name.'}', '{'.$name.'?}'], rawurlencode($value), $uri);
        }

        return '/'.ltrim($uri, '/');
    }

    private function fromResponse(Response $response): ToolOutcome
    {
        $status = $response->getStatusCode();
        $content = (string) $response->getContent();

        if (strlen($content) > self::MAX_BYTES) {
            return new ToolOutcome(true, $this->error('too_large', 'The answer is too large. Narrow the request (use limit and cursor).'), 'too_large');
        }

        $decoded = $content === '' ? [] : json_decode($content, true);

        if ($status >= 400) {
            $code = is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : 'http_'.$status;
            $detail = is_array($decoded) && is_string($decoded['detail'] ?? null) ? $decoded['detail'] : 'The request was refused.';
            $errors = is_array($decoded) && is_array($decoded['errors'] ?? null) ? $decoded['errors'] : null;

            return new ToolOutcome(true, $this->error($code, $detail, $errors), $code);
        }

        if (! is_array($decoded)) {
            return new ToolOutcome(true, $this->error('unsupported_response', 'This endpoint does not answer JSON and cannot be used through MCP.'), 'unsupported_response');
        }

        // The `/v1` next link names the API host; a tool takes the cursor instead.
        if (isset($decoded['links']) && is_array($decoded['links']) && array_key_exists('next', $decoded['links'])) {
            $next = $decoded['links']['next'];
            parse_str((string) parse_url((string) $next, PHP_URL_QUERY), $params);
            unset($decoded['links']);
            $decoded['nextCursor'] = is_string($next) && isset($params['cursor']) ? $params['cursor'] : null;
        }

        if ($response->headers->get('Konventix-Dry-Run') === 'true') {
            $decoded['dryRun'] = true;
        }

        return new ToolOutcome(false, (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    private function fromThrowable(Throwable $e): ToolOutcome
    {
        [$code, $detail, $errors] = match (true) {
            $e instanceof ApiProblem => [$e->problemCode, $e->getMessage(), $e->errors === [] ? null : $e->errors],
            $e instanceof DryRunBlocked => ['dry_run_blocked', $e->getMessage(), null],
            $e instanceof ValidationException => ['validation_failed', 'The request is invalid.', $e->errors()],
            $e instanceof AuthorizationDenied, $e instanceof AuthorizationException => ['forbidden', 'You are not allowed to do that.', null],
            $e instanceof HttpExceptionInterface && $e->getStatusCode() === 403 => ['forbidden', 'You are not allowed to do that.', null],
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => ['not_found', 'Not found.', null],
            $e instanceof ThrottleRequestsException => ['rate_limited', 'Too many requests.', null],
            // Other 4xx carry public copy (a 409 conflict, a 405); a 5xx never does.
            $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 => ['http_'.$e->getStatusCode(), $e->getMessage() !== '' ? $e->getMessage() : 'The request was refused.', null],
            default => ['internal_error', 'Something went wrong.', null],
        };

        if ($code === 'internal_error') {
            // The exception handler decides what is logged; the client only ever sees the fixed text.
            app(ExceptionHandler::class)->report($e);
        }

        return new ToolOutcome(true, $this->error($code, $detail, $errors), $code);
    }

    /**
     * @param  array<array-key, mixed>|null  $errors
     */
    private function error(string $code, string $detail, ?array $errors = null): string
    {
        return (string) json_encode(array_filter(['code' => $code, 'detail' => $detail, 'errors' => $errors], static fn (mixed $v): bool => $v !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
