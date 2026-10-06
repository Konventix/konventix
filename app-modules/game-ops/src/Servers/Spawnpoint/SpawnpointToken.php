<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Spawnpoint;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\Platform\Observability\UnrecordedBodies;

/**
 * The Authentik access token for one Spawnpoint connection (guide §3):
 * client credentials, where Authentik ties the client to a service
 * account, so the request carries `username` and the account's app
 * password beside `client_id`. Cached until 60 s before `expires_in`
 * runs out, keyed by connection and a fingerprint of its secrets, so a
 * rotated secret never reuses the old token. A lock keeps a burst of
 * jobs from fetching one token each.
 *
 * Nothing Authentik answers reaches an exception message: a refusal is
 * reported by status code only, and transport errors are not chained,
 * because their messages carry the request.
 */
final class SpawnpointToken
{
    public const string SCOPES = 'spawnpoint:leases spawnpoint:credentials';

    private const int EARLY_SECONDS = 60;

    /**
     * The token cache's key prefix. `config/telescope.php` lists
     * `game-ops:spawnpoint-token:*` as a hidden CacheWatcher key, because
     * Telescope records a written value and the value is a bearer token.
     */
    public const string CACHE_PREFIX = 'game-ops:spawnpoint-token:';

    /** Connect timeout for every call to Authentik and Spawnpoint. */
    public const int CONNECT_TIMEOUT_SECONDS = 3;

    private const int LOCK_MARGIN_SECONDS = 10;

    /** The request timeout from config, never below one second. */
    public static function timeoutSeconds(): int
    {
        return max(1, (int) config('game-ops.http_timeout', 10));
    }

    public function token(GameOpsConnection $connection): string
    {
        $key = $this->cacheKey($connection);
        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            return Cache::lock($key.':lock', self::timeoutSeconds() + self::CONNECT_TIMEOUT_SECONDS + self::LOCK_MARGIN_SECONDS)->block(5, function () use ($connection, $key): string {
                $cached = Cache::get($key);

                if (is_string($cached) && $cached !== '') {
                    return $cached;
                }

                [$token, $expiresIn] = $this->fetch($connection);

                if ($expiresIn - self::EARLY_SECONDS > 0) {
                    Cache::put($key, $token, $expiresIn - self::EARLY_SECONDS);
                }

                return $token;
            });
        } catch (LockTimeoutException) {
            throw new ProviderUnavailable('Spawnpoint token: another worker is still fetching the token.');
        }
    }

    public function forget(GameOpsConnection $connection): void
    {
        Cache::forget($this->cacheKey($connection));
    }

    /**
     * @return array{0: string, 1: int} the token and its lifetime in seconds
     */
    private function fetch(GameOpsConnection $connection): array
    {
        $fields = [
            'token_url' => $connection->secret('token_url'),
            'client_id' => $connection->secret('client_id'),
            'username' => $connection->secret('username'),
            'password' => $connection->secret('password'),
        ];

        foreach ($fields as $field => $value) {
            if ($value === null || $value === '') {
                throw new ProviderMisconfigured("Spawnpoint token: the connection has no {$field}.");
            }
        }

        try {
            $response = Http::asForm()
                ->withAttributes([GameOpsMetrics::PROVIDER_ATTRIBUTE => 'authentik'])
                ->withHeaders(UnrecordedBodies::headers())
                ->acceptJson()
                ->timeout(self::timeoutSeconds())
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->post((string) $fields['token_url'], [
                    'grant_type' => 'client_credentials',
                    'client_id' => $fields['client_id'],
                    'username' => $fields['username'],
                    'password' => $fields['password'],
                    'scope' => self::SCOPES,
                ]);
        } catch (ConnectionException) {
            throw new ProviderUnavailable('Spawnpoint token: Authentik is unreachable.');
        }

        if ($response->serverError()) {
            throw new ProviderUnavailable(sprintf('Spawnpoint token: Authentik answered %d.', $response->status()));
        }

        if (! $response->successful()) {
            throw new ProviderMisconfigured(sprintf('Spawnpoint token: Authentik refused the client credentials (%d).', $response->status()));
        }

        $token = $response->json('access_token');
        $expiresIn = $response->json('expires_in');

        if (! is_string($token) || $token === '') {
            throw new ProviderMisconfigured('Spawnpoint token: Authentik answered without an access token.');
        }

        return [$token, is_numeric($expiresIn) ? (int) $expiresIn : 300];
    }

    private function cacheKey(GameOpsConnection $connection): string
    {
        return self::CACHE_PREFIX.$connection->getKey().':'.$connection->secretsFingerprint();
    }
}
