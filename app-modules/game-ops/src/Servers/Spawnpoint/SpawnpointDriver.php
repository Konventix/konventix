<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Spawnpoint;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Servers\Lease;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Servers\LeaseRequest;
use Konventix\GameOps\Servers\LeaseUnconfirmed;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\RenewsLeases;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;
use Konventix\GameOps\Servers\ServerProvider;
use Konventix\GameOps\Servers\TemplateInfo;

/**
 * GameOps' server provider over Spawnpoint's lease API (contract
 * `api-v0.2.2`, guide §4–§7):
 * - `acquire` → `POST /v1/leases` with the session's Idempotency-Key; a
 *   replay answers 200 with the lease in its current phase.
 * - `status` → `GET /v1/leases/{id}`; Spawnpoint's own "lease not found"
 *   means gone, answered as null. Any other 404 (an ingress default
 *   backend, a proxy) is `LeaseUnconfirmed`, never gone (C2, RUN-02).
 * - `credentials` → only in `Ready`; the values go straight into
 *   `ServerCredentials` and nowhere else.
 * - `release` → `DELETE`; 202, 204 and 404 are all "done".
 * - `renew` → a new total TTL, grow-only.
 * - `leasesLabelled` → the resync list, paged by 100 and restarted once
 *   on an expired continue token.
 * - `templates` → cached ten minutes per connection and secrets.
 *
 * Lease ids are checked against the contract's pattern before they go
 * into a path, so nothing Spawnpoint or a webhook hands us can walk the
 * URL.
 */
final class SpawnpointDriver implements RenewsLeases, ServerProvider
{
    private const string LEASE_ID = '/^lease-[0-9a-f]{16}$/';

    private const int PAGE = 100;

    /** A list that is still going after this many pages is a server repeating its token. */
    private const int MAX_PAGES = 50;

    public function __construct(private readonly SpawnpointClient $client) {}

    public static function templatesCacheKey(GameOpsConnection $connection): string
    {
        return 'game-ops:spawnpoint-templates:'.$connection->getKey().':'.$connection->secretsFingerprint();
    }

    public function acquire(GameOpsConnection $connection, LeaseRequest $request): Lease
    {
        $request = $this->clampedToTemplate($connection, $request);

        $response = $this->client->send(
            $connection,
            'acquire',
            'POST',
            '/v1/leases',
            json: $request->body(),
            headers: ['Idempotency-Key' => $request->idempotencyKey],
        );

        return $this->lease($response->json());
    }

    public function status(GameOpsConnection $connection, string $leaseId): ?Lease
    {
        $response = $this->client->send($connection, 'status', 'GET', $this->path($leaseId), accept: [404]);

        if ($response->status() !== 404) {
            return $this->lease($response->json());
        }

        if (! $this->isLeaseNotFound($response, $leaseId)) {
            throw new LeaseUnconfirmed('Spawnpoint status: a 404 that is not Spawnpoint\'s own "lease not found" (an ingress or a proxy answered); the lease is not taken as gone.');
        }

        return null;
    }

    public function credentials(GameOpsConnection $connection, string $leaseId): ServerCredentials
    {
        $response = $this->client->send($connection, 'credentials', 'GET', $this->path($leaseId).'/credentials');
        $rcon = $response->json('rconPassword');
        $server = $response->json('serverPassword');

        if (! is_string($rcon) || $rcon === '' || ! is_string($server)) {
            throw new ProviderRejected('Spawnpoint credentials: the answer lacks rconPassword or serverPassword.');
        }

        return new ServerCredentials($rcon, $server);
    }

    public function release(GameOpsConnection $connection, string $leaseId): void
    {
        $this->client->send($connection, 'release', 'DELETE', $this->path($leaseId), accept: [404]);
    }

    public function renew(GameOpsConnection $connection, string $leaseId, int $totalTtlSeconds): Lease
    {
        $response = $this->client->send($connection, 'renew', 'POST', $this->path($leaseId).'/renew', json: ['ttlSeconds' => $totalTtlSeconds]);

        return $this->lease($response->json());
    }

    /**
     * @return list<Lease>
     */
    public function leasesLabelled(GameOpsConnection $connection, string $key, string $value): array
    {
        for ($restart = 0; $restart < 2; $restart++) {
            $leases = [];
            $continue = null;
            $pages = 0;

            do {
                if (++$pages > self::MAX_PAGES) {
                    throw new ProviderUnavailable('Spawnpoint list: the lease list did not end.');
                }

                $query = ['label' => $key.'='.$value, 'limit' => self::PAGE] + ($continue === null ? [] : ['continue' => $continue]);
                $response = $this->client->send($connection, 'list', 'GET', '/v1/leases', query: $query, accept: [410]);

                if ($response->status() === 410) {
                    continue 2;
                }

                foreach ((array) $response->json('items', []) as $item) {
                    $leases[] = $this->lease($item);
                }

                $next = $response->json('continue');
                $continue = is_string($next) && $next !== '' ? $next : null;
            } while ($continue !== null);

            return $leases;
        }

        throw new ProviderUnavailable('Spawnpoint list: the continue token expired twice in a row.');
    }

    /**
     * @return list<TemplateInfo>
     */
    public function templates(GameOpsConnection $connection): array
    {
        /** @var list<array<string, mixed>> $items */
        $items = Cache::remember(
            self::templatesCacheKey($connection),
            (int) config('game-ops.template_cache_seconds', 600),
            fn (): array => array_values(array_filter(
                (array) $this->client->send($connection, 'templates', 'GET', '/v1/templates')->json('items', []),
                'is_array',
            )),
        );

        return array_map(static fn (array $item): TemplateInfo => new TemplateInfo(
            name: (string) ($item['name'] ?? ''),
            game: (string) ($item['game'] ?? ''),
            buildPolicy: (string) ($item['buildPolicy'] ?? ''),
            activeBuild: isset($item['activeBuild']) && is_string($item['activeBuild']) ? $item['activeBuild'] : null,
            readyServers: (int) ($item['readyServers'] ?? 0),
            defaultTtlSeconds: (int) ($item['defaultTTLSeconds'] ?? 0),
            maxTtlSeconds: (int) ($item['maxTTLSeconds'] ?? 0),
        ), $items);
    }

    /**
     * Spec §6.2: the mode's TTL, clamped to the template's maxTTLSeconds
     * (Spawnpoint rejects more with 422 `ttl-exceeds-max` instead of
     * capping, guide §5). The template list is cached ten minutes, so a
     * retried job sends the identical body and the idempotency check holds.
     * An unknown template or an unreachable list leaves the TTL alone;
     * Spawnpoint's own answer then decides.
     */
    private function clampedToTemplate(GameOpsConnection $connection, LeaseRequest $request): LeaseRequest
    {
        try {
            $templates = $this->templates($connection);
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected) {
            return $request;
        }

        foreach ($templates as $template) {
            if ($template->name === $request->template && $template->maxTtlSeconds > 0 && $request->ttlSeconds > $template->maxTtlSeconds) {
                return new LeaseRequest($request->idempotencyKey, $request->template, $template->maxTtlSeconds, $request->labels);
            }
        }

        return $request;
    }

    /**
     * Spawnpoint's own answer for a lease it does not have (its API's
     * `leaseNotFound`, read past its cache): `application/problem+json`,
     * status 404, type `about:blank` and detail `lease <id> not found`, or a
     * dedicated `.../lease-not-found` type should Spawnpoint ever add one.
     * An ingress or a proxy answers 404 with HTML, plain text or a problem
     * that does not name this lease. The detail is only compared, never
     * passed on (`SpawnpointProblem`'s rule: it echoes the request).
     */
    private function isLeaseNotFound(Response $response, string $leaseId): bool
    {
        if (! str_contains(strtolower((string) $response->header('Content-Type')), 'application/problem+json')) {
            return false;
        }

        $json = $response->json();

        if (! is_array($json) || ($json['status'] ?? null) !== 404) {
            return false;
        }

        $type = $json['type'] ?? null;

        if ($type === 'https://spawnpoint.sxcs.de/problems/lease-not-found') {
            return true;
        }

        return $type === 'about:blank' && ($json['detail'] ?? null) === "lease {$leaseId} not found";
    }

    private function path(string $leaseId): string
    {
        if (preg_match(self::LEASE_ID, $leaseId) !== 1) {
            throw new ProviderRejected('Spawnpoint: refusing a lease id that does not match the contract.');
        }

        return '/v1/leases/'.$leaseId;
    }

    private function lease(mixed $json): Lease
    {
        if (! is_array($json) || ! is_string($json['id'] ?? null) || ! is_string($json['phase'] ?? null)) {
            throw new ProviderRejected('Spawnpoint answered a lease without id or phase.');
        }

        $phase = LeasePhase::tryFrom($json['phase'])
            ?? throw new ProviderRejected('Spawnpoint answered an unknown lease phase.');
        $endpoint = $json['endpoint'] ?? null;
        $labels = is_array($json['labels'] ?? null) ? $json['labels'] : [];

        return new Lease(
            id: $json['id'],
            phase: $phase,
            labels: array_map(strval(...), $labels),
            ttlSeconds: (int) ($json['ttlSeconds'] ?? 0),
            endpoint: is_array($endpoint) && is_string($endpoint['host'] ?? null)
                ? new ServerEndpoint($endpoint['host'], (int) ($endpoint['port'] ?? 0), isset($endpoint['tvPort']) ? (int) $endpoint['tvPort'] : null)
                : null,
            allocatedAt: $this->time($json['allocatedAt'] ?? null),
            expiresAt: $this->time($json['expiresAt'] ?? null),
            message: is_string($json['message'] ?? null) ? mb_substr($json['message'], 0, 500) : null,
        );
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            throw new ProviderRejected('Spawnpoint answered a lease with a timestamp that is not a date.');
        }
    }
}
