<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Spawnpoint;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\Platform\Observability\UnrecordedBodies;

/**
 * Every call to Spawnpoint's `/v1` API goes through here (guide §3, §9):
 * the connection's base URL, the cached Authentik token, a bounded
 * timeout, and exactly one token refresh on a 401. A second 401 is a
 * configuration error, never a retry loop.
 *
 * A 2xx answer, or a status the caller lists in `$accept` (a 404 that
 * means "gone"), is returned. Everything else becomes one of the three
 * provider exceptions through `SpawnpointProblem`. `->throw()` is never
 * used: Laravel's `RequestException` puts the response body into its
 * message, and the body may echo what we sent.
 */
final class SpawnpointClient
{
    public function __construct(private readonly SpawnpointToken $tokens) {}

    /**
     * @param  array<string, scalar>  $query
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $headers
     * @param  list<int>  $accept  non-2xx statuses the caller handles itself
     */
    public function send(
        GameOpsConnection $connection,
        string $operation,
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
        array $headers = [],
        array $accept = [],
    ): Response {
        $response = $this->attempt($connection, $operation, $method, $path, $query, $json, $headers);

        if ($response->status() === 401) {
            $this->tokens->forget($connection);
            $response = $this->attempt($connection, $operation, $method, $path, $query, $json, $headers);

            if ($response->status() === 401) {
                throw new ProviderMisconfigured("Spawnpoint {$operation}: the access token was refused twice (401).");
            }
        }

        if ($response->successful() || in_array($response->status(), $accept, true)) {
            return $response;
        }

        throw SpawnpointProblem::of($response)->exception($operation);
    }

    /**
     * @param  array<string, scalar>  $query
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $headers
     */
    private function attempt(
        GameOpsConnection $connection,
        string $operation,
        string $method,
        string $path,
        array $query,
        ?array $json,
        array $headers,
    ): Response {
        $options = array_filter(['query' => $query, 'json' => $json], static fn (?array $value): bool => $value !== null && $value !== []);

        try {
            return Http::baseUrl(rtrim($connection->base_url, '/'))
                ->withAttributes([GameOpsMetrics::PROVIDER_ATTRIBUTE => 'spawnpoint'])
                ->withToken($this->tokens->token($connection))
                ->acceptJson()
                ->withHeaders([...UnrecordedBodies::headers(), ...$headers])
                ->timeout(SpawnpointToken::timeoutSeconds())
                ->connectTimeout(SpawnpointToken::CONNECT_TIMEOUT_SECONDS)
                ->send($method, $path, $options);
        } catch (ConnectionException) {
            throw new ProviderUnavailable("Spawnpoint {$operation}: connection failed.");
        }
    }
}
