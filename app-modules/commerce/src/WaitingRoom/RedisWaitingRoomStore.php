<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

use Carbon\CarbonImmutable;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * `WaitingRoomStore` on Redis (ADR-0047 point 5) — the door a real rush
 * stands behind. One sorted set per brand for the queue (score =
 * `microtime(true)`, so `ZPOPMIN` always pops arrival order); one hash per
 * ticket holding what a holding page (Task 13) needs to show; one string
 * per signed-in user so a second visit finds the same ticket; one counter
 * per brand+network key (an HMAC of the IPv4 address or IPv6 /64,
 * {@see NetworkKey}) for the network ceiling, and one per brand+browser
 * (`waiting-room:{brand}:client:{clientId}`, the id in the `wr_client`
 * cookie) for the per-browser cap (#133), both living one hour.
 *
 * `Redis::connection(config('commerce.waiting_room.connection'))` — its own
 * connection (`config/database.php`'s `waiting-room` block, a separate
 * Redis DB from cache and sessions), so a `FLUSHDB` against one never
 * drops the other, and queue traffic never contends with session/cache
 * traffic on the same keyspace.
 */
final class RedisWaitingRoomStore implements WaitingRoomStore
{
    /**
     * A ticket's hash outlives its queue membership — a holding page still
     * needs `intendedUrl()`/`admittedUntil()` well after `admitNext()` pops
     * it — but must not linger forever if it is never admitted at all.
     */
    private const TICKET_TTL_SECONDS = 7200;

    private const USER_TTL_SECONDS = 7200;

    private const IP_TTL_SECONDS = 3600;

    private const CLIENT_TTL_SECONDS = 3600;

    public function enqueue(string $brandId, string $ticketId, string $intendedUrl, ?string $userId): int
    {
        $redis = $this->connection();
        $ticketKey = $this->ticketKey($brandId, $ticketId);

        $redis->zadd($this->queueKey($brandId), microtime(true), $ticketId);
        $redis->hmset($ticketKey, [
            'url' => $intendedUrl,
            'user' => $userId ?? '',
            'admitted_at' => '',
            'expires_at' => '',
        ]);
        $redis->expire($ticketKey, self::TICKET_TTL_SECONDS);

        if ($userId !== null) {
            $redis->setex($this->userKey($brandId, $userId), self::USER_TTL_SECONDS, $ticketId);
        }

        return $this->positionOf($brandId, $ticketId) ?? 1;
    }

    /**
     * ZRANK + ZCARD + HMGET in one script: one round trip per poll. Missing
     * values come back as -1 / ''. The expiry comparison stays in PHP
     * because the hash stores ISO-8601 strings.
     */
    private const SNAPSHOT_SCRIPT = <<<'LUA'
        local rank = redis.call('ZRANK', KEYS[1], ARGV[1])
        local depth = redis.call('ZCARD', KEYS[1])
        local fields = redis.call('HMGET', KEYS[2], 'expires_at', 'url')
        if not rank then rank = -1 end
        return { rank, depth, fields[1] or '', fields[2] or '' }
        LUA;

    public function snapshot(string $brandId, ?string $ticketId): WaitingRoomSnapshot
    {
        $ticketId ??= '';
        $connection = $this->connection();

        // Laravel's phpredis wrapper takes (script, key count, ...keys, ...args).
        if (! $connection instanceof PhpRedisConnection) {
            throw new RuntimeException('The waiting-room store needs the phpredis client (REDIS_CLIENT=phpredis).');
        }

        $result = $connection->eval(
            self::SNAPSHOT_SCRIPT,
            2,
            $this->queueKey($brandId),
            $this->ticketKey($brandId, $ticketId),
            $ticketId,
        );

        if (! is_array($result) || count($result) < 4) {
            throw new RuntimeException('The waiting-room status script returned an unexpected answer.');
        }

        [$rank, $depth, $expiresAt, $url] = $result;

        return new WaitingRoomSnapshot(
            position: (int) $rank >= 0 ? (int) $rank + 1 : null,
            admitted: is_string($expiresAt) && $expiresAt !== '' && CarbonImmutable::parse($expiresAt)->isFuture(),
            intendedUrl: is_string($url) && $url !== '' ? $url : null,
            depth: (int) $depth,
        );
    }

    public function positionOf(string $brandId, string $ticketId): ?int
    {
        $rank = $this->connection()->zrank($this->queueKey($brandId), $ticketId);

        return is_int($rank) ? $rank + 1 : null;
    }

    /**
     * The `[member => score, ...]` shape this reads relies on phpredis'
     * `zPopMin` specifically (`REDIS_CLIENT=phpredis`, pinned in
     * `.env.example`) — Predis' return shape for the same call differs,
     * and a silent switch between the two would reorder or drop arrivals
     * without a single line here changing. `tests/RedisWaitingRoomStoreTest.php`
     * runs this against a real Redis connection and is the guard: it fails
     * loudly if a client swap or a phpredis upgrade ever changes the shape.
     */
    public function admitNext(string $brandId, int $count): array
    {
        if ($count <= 0) {
            return [];
        }

        $popped = $this->connection()->zpopmin($this->queueKey($brandId), $count);

        if (! is_array($popped)) {
            return [];
        }

        // phpredis' zPopMin returns [member => score, ...] with the lowest
        // scores (earliest arrivals) first — exactly arrival order.
        return array_map(strval(...), array_keys($popped));
    }

    public function markAdmitted(string $brandId, string $ticketId, CarbonImmutable $admittedAt, CarbonImmutable $expiresAt): void
    {
        $redis = $this->connection();
        $ticketKey = $this->ticketKey($brandId, $ticketId);

        $redis->hmset($ticketKey, [
            'admitted_at' => $admittedAt->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
        $redis->expire($ticketKey, self::TICKET_TTL_SECONDS);
    }

    public function isAdmitted(string $brandId, string $ticketId): bool
    {
        $expiresAt = $this->admittedUntil($brandId, $ticketId);

        return $expiresAt !== null && $expiresAt->isFuture();
    }

    public function admittedUntil(string $brandId, string $ticketId): ?CarbonImmutable
    {
        $value = $this->stringField($brandId, $ticketId, 'expires_at');

        return $value === null ? null : CarbonImmutable::parse($value);
    }

    public function depth(string $brandId): int
    {
        return (int) $this->connection()->zcard($this->queueKey($brandId));
    }

    public function intendedUrl(string $brandId, string $ticketId): ?string
    {
        return $this->stringField($brandId, $ticketId, 'url');
    }

    public function ticketForUser(string $brandId, string $userId): ?string
    {
        $value = $this->connection()->get($this->userKey($brandId, $userId));

        return is_string($value) ? $value : null;
    }

    public function forget(string $brandId, string $ticketId): void
    {
        $redis = $this->connection();

        $redis->del($this->ticketKey($brandId, $ticketId));
        $redis->zrem($this->queueKey($brandId), $ticketId);
    }

    public function incrementIpAttempts(string $brandId, string $networkKey): int
    {
        return $this->incrementWithin($this->ipKey($brandId, $networkKey), self::IP_TTL_SECONDS);
    }

    public function ipWindowResetsIn(string $brandId, string $networkKey): int
    {
        // phpredis answers -1 for a key with no expiry and -2 for one that
        // is already gone; both mean "no deadline to read", and the honest
        // answer then is the whole window rather than zero.
        $ttl = (int) $this->connection()->ttl($this->ipKey($brandId, $networkKey));

        return $ttl > 0 ? $ttl : self::IP_TTL_SECONDS;
    }

    /**
     * `INCR` only if the key exists, else 0, in one script. The key exists
     * exactly while its window runs — it is created with its deadline in
     * one transaction ({@see incrementWithin()}) — and `INCR` leaves that
     * deadline alone. An `EXISTS` and an `INCR` sent apart left a gap in
     * which the key could lapse: the `INCR` then re-seeded the window
     * without the caller having charged the network for it (#367).
     */
    private const INCREMENT_IF_OPEN_SCRIPT = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 1 then
            return redis.call('INCR', KEYS[1])
        end
        return 0
        LUA;

    public function incrementOpenClientAttempts(string $brandId, string $clientId): int
    {
        $connection = $this->connection();

        // Laravel's phpredis wrapper takes (script, key count, ...keys, ...args).
        if (! $connection instanceof PhpRedisConnection) {
            throw new RuntimeException('The waiting-room store needs the phpredis client (REDIS_CLIENT=phpredis).');
        }

        $result = $connection->eval(self::INCREMENT_IF_OPEN_SCRIPT, 1, $this->clientKey($brandId, $clientId));

        // Anything but an integer is a failed script. Read as 0 it would
        // charge the network for a window that may be running; read as a
        // count it would wave the request past the cap. It fails loudly,
        // like a failed INCR in incrementWithin().
        if (! is_int($result)) {
            throw new RuntimeException("Waiting-room counter for client {$clientId} could not be incremented.");
        }

        return $result;
    }

    public function incrementClientAttempts(string $brandId, string $clientId): int
    {
        return $this->incrementWithin($this->clientKey($brandId, $clientId), self::CLIENT_TTL_SECONDS);
    }

    public function clientWindowResetsIn(string $brandId, string $clientId): int
    {
        // -1 (no expiry) and -2 (gone) read as the whole window, as for
        // the IP counter.
        $ttl = (int) $this->connection()->ttl($this->clientKey($brandId, $clientId));

        return $ttl > 0 ? $ttl : self::CLIENT_TTL_SECONDS;
    }

    public function recordAdmissionRun(string $brandId): void
    {
        $this->connection()->set($this->lastAdmissionKey($brandId), CarbonImmutable::now()->toIso8601String());
    }

    public function lastAdmissionAt(string $brandId): ?CarbonImmutable
    {
        $value = $this->connection()->get($this->lastAdmissionKey($brandId));

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }

    /**
     * `SCAN` over `waiting-room:{brand}:*` in pages of a thousand, never
     * `KEYS`: the instance keeps serving every other brand's queue while
     * this runs. The raw phpredis client is used because Laravel's `scan()`
     * wrapper neither prefixes the pattern nor exposes the cursor by
     * reference. The client prefixes every command it sends but not a
     * `SCAN` pattern, and it returns the names it finds with the prefix
     * on — so the pattern is prefixed by hand and every name is stripped
     * again before `DEL`, which would otherwise prefix it twice and
     * delete nothing (the trap `RedisWaitingRoomStoreTest`'s cleanup
     * helper describes).
     */
    public function forgetBrand(string $brandId): int
    {
        /** @var \Redis $client */
        $client = $this->connection()->client();
        $prefix = (string) $client->getOption(\Redis::OPT_PREFIX);
        $pattern = $prefix."waiting-room:{$brandId}:*";
        $forgotten = 0;
        $cursor = null;

        do {
            $keys = $client->scan($cursor, $pattern, 1000);

            if (is_array($keys) && $keys !== []) {
                $names = array_map(static fn (string $key): string => substr($key, strlen($prefix)), $keys);
                $forgotten += (int) $client->del($names);
            }
        } while ($cursor > 0);

        return $forgotten;
    }

    /**
     * One fixed window per key, counted from its first increment. The
     * seed (`SET … EX … NX`) and the `INCR` run in one MULTI/EXEC, so no
     * crash between two round trips can leave a counter without a
     * deadline — a TTL-less IP key would refuse that address for good.
     * `NX` leaves a running window's deadline alone, and `INCR` keeps it.
     *
     * `transaction()` goes straight to phpredis and so bypasses
     * `command()`'s reconnect handling: after a "went away" this one
     * request fails, and the next command on the connection reconnects.
     */
    private function incrementWithin(string $key, int $ttlSeconds): int
    {
        $connection = $this->connection();

        // MULTI/EXEC through phpredis, the client this store is written
        // and tested against (see admitNext()'s return shapes).
        if (! $connection instanceof PhpRedisConnection) {
            throw new RuntimeException('The waiting-room store needs the phpredis client (REDIS_CLIENT=phpredis).');
        }

        $results = $connection->transaction(function (\Redis $transaction) use ($key, $ttlSeconds): void {
            $transaction->set($key, 0, ['nx', 'ex' => $ttlSeconds]);
            $transaction->incr($key);
        });

        // An aborted transaction answers false; counting it as zero would
        // wave the request past the cap, so it fails loudly like a failed
        // INCR always did.
        if (! is_array($results) || ! is_int($results[1] ?? null)) {
            throw new RuntimeException("Waiting-room counter {$key} could not be incremented.");
        }

        return (int) $results[1];
    }

    private function stringField(string $brandId, string $ticketId, string $field): ?string
    {
        $value = $this->connection()->hget($this->ticketKey($brandId, $ticketId), $field);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function connection(): Connection
    {
        return Redis::connection(config('commerce.waiting_room.connection'));
    }

    private function queueKey(string $brandId): string
    {
        return "waiting-room:{$brandId}:queue";
    }

    private function ticketKey(string $brandId, string $ticketId): string
    {
        return "waiting-room:{$brandId}:ticket:{$ticketId}";
    }

    private function userKey(string $brandId, string $userId): string
    {
        return "waiting-room:{$brandId}:user:{$userId}";
    }

    private function ipKey(string $brandId, string $networkKey): string
    {
        return "waiting-room:{$brandId}:ip:{$networkKey}";
    }

    private function clientKey(string $brandId, string $clientId): string
    {
        return "waiting-room:{$brandId}:client:{$clientId}";
    }

    private function lastAdmissionKey(string $brandId): string
    {
        return "waiting-room:{$brandId}:last_admission";
    }
}
