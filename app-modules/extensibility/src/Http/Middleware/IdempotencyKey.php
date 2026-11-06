<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Extensibility\Mcp\McpPrincipal;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Idempotency-Key` on creating POSTs (spec §1.4): the same key and token
 * within 24 h answers the stored response; a different body is a conflict.
 *
 * Replays and their lock live on the persistent store (`cache.persistent_store`,
 * the noeviction instance, 0.24.0 spec §3): an LRU pass on the cache instance
 * must not turn a retried payment or import into a second one.
 */
final class IdempotencyKey
{
    private const int TTL_SECONDS = 86_400;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        // A dry run's response is cached beyond the rollback, so it never takes part.
        if (! $request->isMethod('POST') || $key === null || $key === '' || $request->boolean('dryRun')) {
            return $next($request);
        }

        if (strlen($key) > 255) {
            throw new ApiProblem(422, 'validation_failed', 'Idempotency-Key is too long.', ['Idempotency-Key' => ['At most 255 characters.']]);
        }

        $user = $request->user('api') ?? $request->user('mcp');

        if ($user === null) {
            return $next($request);
        }

        // Keyed on the caller: the token, or (MCP) the person AND the client they approved,
        // so one client's key can never replay another's answer.
        $principal = $request->attributes->get(AuthenticateMcpToken::PRINCIPAL);
        $tokenId = (string) $user->getAuthIdentifier().($principal instanceof McpPrincipal ? ':'.$principal->clientId : '');
        $cacheKey = 'api-idem:'.$tokenId.':'.hash('sha256', $key);
        // The same key and body on another query (`?source=a` vs `?source=b`) is another request;
        // `dryRun` is excluded because a dry run never takes part.
        $query = $request->query();
        unset($query['dryRun']);
        ksort($query);
        $bodyHash = hash('sha256', $request->method().' '.$request->path().'?'.http_build_query($query)."\n".$request->getContent().$this->uploadedFiles($request));

        $store = (string) config('cache.persistent_store');
        $cache = Cache::store($store);
        $stored = $cache->get($cacheKey);

        if (is_array($stored)) {
            return $this->replay($stored, $bodyHash);
        }

        $lockProvider = $cache->getStore();

        if (! $lockProvider instanceof LockProvider) {
            throw new LogicException("The {$store} cache store must support locks.");
        }

        $lock = $lockProvider->lock($cacheKey.':lock', 300);

        if (! $lock->get()) {
            throw new ApiProblem(409, 'idempotency_key_in_flight', 'A request with this key is still running.');
        }

        try {
            $stored = $cache->get($cacheKey);

            if (is_array($stored)) {
                return $this->replay($stored, $bodyHash);
            }

            $response = $next($request);

            if ($response->getStatusCode() < 500) {
                $cache->put($cacheKey, [
                    'bodyHash' => $bodyHash,
                    'status' => $response->getStatusCode(),
                    'headers' => array_filter([
                        'Content-Type' => $response->headers->get('Content-Type'),
                        'Location' => $response->headers->get('Location'),
                    ]),
                    'content' => $response->getContent(),
                ], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * A multipart body has no raw content to hash (PHP consumes it), so the
     * uploaded files stand for it: name and bytes of each, by field. Without
     * this, two different files under one key would look like the same request
     * and the second would be answered with the first's item. The upload's one
     * text field, `altText`, is part of it too.
     */
    private function uploadedFiles(Request $request): string
    {
        $hashes = [];

        foreach ($request->allFiles() as $field => $file) {
            foreach (Arr::wrap($file) as $upload) {
                $hashes[] = $field.':'.$upload->getClientOriginalName().':'.(string) hash_file('sha256', $upload->getRealPath());
            }
        }

        if ($hashes === []) {
            return '';
        }

        $alt = $request->input('altText');

        return "\nfiles:".implode(',', $hashes)."\nalt:".(is_string($alt) ? $alt : '');
    }

    /**
     * @param  array<mixed, mixed>  $stored
     */
    private function replay(array $stored, string $bodyHash): Response
    {
        if (! hash_equals((string) $stored['bodyHash'], $bodyHash)) {
            throw new ApiProblem(409, 'idempotency_key_reused', 'This key was used with a different request body.');
        }

        return new Response((string) $stored['content'], (int) $stored['status'], [...(array) $stored['headers'], 'Idempotent-Replayed' => 'true']);
    }
}
