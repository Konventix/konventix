<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Testing;

use Carbon\CarbonImmutable;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Servers\Lease;
use Konventix\GameOps\Servers\LeaseKeys;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Servers\LeaseRequest;
use Konventix\GameOps\Servers\RenewsLeases;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;
use Konventix\GameOps\Servers\ServerProvider;
use Konventix\GameOps\Servers\TemplateInfo;
use Throwable;

/**
 * An in-memory Spawnpoint for tests and local development (the SPEC asks
 * for fakes before any real driver). It derives lease ids the way
 * Spawnpoint does, replays an acquire for a known key, records every call,
 * and can be scripted: the next acquire's answer, a status per lease, the
 * next call's exception.
 */
final class FakeServerProvider implements RenewsLeases, ServerProvider
{
    /** @var list<LeaseRequest> */
    public array $acquired = [];

    /** @var list<string> */
    public array $released = [];

    /** @var list<array{0: string, 1: int}> */
    public array $renewed = [];

    /** @var list<string> */
    public array $statusCalls = [];

    /** @var list<string> */
    public array $credentialCalls = [];

    /** @var array<string, Lease|null> lease id => current lease (null = gone) */
    private array $leases = [];

    /** @var array<string, ServerCredentials> */
    private array $credentials = [];

    private ?Lease $nextAcquire = null;

    private ?Throwable $nextFailure = null;

    /** @var list<TemplateInfo> */
    private array $templates;

    public function __construct()
    {
        $this->templates = [new TemplateInfo('cs2-competitive', 'cs2', 'manual', 'cs2-12345678', 2, 7200, 21600)];
    }

    public static function leaseIdFor(string $key): string
    {
        return LeaseKeys::leaseIdFor($key);
    }

    /**
     * @param  array<string, string>  $labels
     */
    public static function readyLease(string $id, array $labels = [], ?CarbonImmutable $allocatedAt = null, int $ttlSeconds = 7200): Lease
    {
        $allocatedAt ??= CarbonImmutable::now();

        return new Lease(
            id: $id,
            phase: LeasePhase::Ready,
            labels: $labels,
            ttlSeconds: $ttlSeconds,
            endpoint: new ServerEndpoint('10.99.142.111', 27015, 27020),
            allocatedAt: $allocatedAt,
            expiresAt: $allocatedAt->addSeconds($ttlSeconds),
            message: null,
        );
    }

    /**
     * @param  array<string, string>  $labels
     */
    public static function pendingLease(string $id, array $labels = [], int $ttlSeconds = 7200): Lease
    {
        return new Lease($id, LeasePhase::Pending, $labels, $ttlSeconds, null, null, null, null);
    }

    public function nextAcquire(Lease $lease): void
    {
        $this->nextAcquire = $lease;
    }

    public function failNext(Throwable $exception): void
    {
        $this->nextFailure = $exception;
    }

    public function setStatus(string $leaseId, ?Lease $lease): void
    {
        $this->leases[$leaseId] = $lease;
    }

    public function setCredentials(string $leaseId, ServerCredentials $credentials): void
    {
        $this->credentials[$leaseId] = $credentials;
    }

    /**
     * @param  list<TemplateInfo>  $templates
     */
    public function setTemplates(array $templates): void
    {
        $this->templates = $templates;
    }

    public function acquire(GameOpsConnection $connection, LeaseRequest $request): Lease
    {
        $this->acquired[] = $request;
        $this->throwIfScripted();

        $id = self::leaseIdFor($request->idempotencyKey);

        if ($this->nextAcquire !== null) {
            $lease = $this->nextAcquire;
            $this->nextAcquire = null;

            return $this->leases[$id] = $lease;
        }

        return $this->leases[$id] ??= self::pendingLease($id, $request->labels, $request->ttlSeconds);
    }

    public function status(GameOpsConnection $connection, string $leaseId): ?Lease
    {
        $this->statusCalls[] = $leaseId;
        $this->throwIfScripted();

        return $this->leases[$leaseId] ?? null;
    }

    public function credentials(GameOpsConnection $connection, string $leaseId): ServerCredentials
    {
        $this->credentialCalls[] = $leaseId;
        $this->throwIfScripted();

        return $this->credentials[$leaseId] ?? new ServerCredentials('fake-rcon-password', 'fake-server-password');
    }

    public function release(GameOpsConnection $connection, string $leaseId): void
    {
        $this->released[] = $leaseId;
        $this->throwIfScripted();

        $lease = $this->leases[$leaseId] ?? null;

        if ($lease !== null) {
            $this->leases[$leaseId] = new Lease($lease->id, LeasePhase::Released, $lease->labels, $lease->ttlSeconds, $lease->endpoint, $lease->allocatedAt, $lease->expiresAt, null);
        }
    }

    public function leasesLabelled(GameOpsConnection $connection, string $key, string $value): array
    {
        $this->throwIfScripted();

        return array_values(array_filter(
            $this->leases,
            static fn (?Lease $lease): bool => $lease !== null && ($lease->labels[$key] ?? null) === $value,
        ));
    }

    public function templates(GameOpsConnection $connection): array
    {
        $this->throwIfScripted();

        return $this->templates;
    }

    public function renew(GameOpsConnection $connection, string $leaseId, int $totalTtlSeconds): Lease
    {
        $this->renewed[] = [$leaseId, $totalTtlSeconds];
        $this->throwIfScripted();

        $lease = $this->leases[$leaseId] ?? self::readyLease($leaseId);
        $allocatedAt = $lease->allocatedAt ?? CarbonImmutable::now();

        return $this->leases[$leaseId] = new Lease(
            $lease->id,
            $lease->phase,
            $lease->labels,
            $totalTtlSeconds,
            $lease->endpoint,
            $allocatedAt,
            $allocatedAt->addSeconds($totalTtlSeconds),
            null,
        );
    }

    private function throwIfScripted(): void
    {
        if ($this->nextFailure !== null) {
            $failure = $this->nextFailure;
            $this->nextFailure = null;

            throw $failure;
        }
    }
}
