<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Actions\RecordAllocationFailed;
use Konventix\GameOps\Actions\RecordLeaseRequested;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Jobs\Concerns\HonoursRetryAfter;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\LeaseKeys;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Sessions\BrandConnections;
use Konventix\GameOps\Sessions\LeaseRequests;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

/**
 * `POST /v1/leases` for one deployment (spec §6.2), outside every
 * transaction. The body is rebuilt from rows each try, identical, so an
 * unavailable Spawnpoint is simply retried (3 tries, 5/20/60 s, or the
 * `Retry-After` it named); an
 * exhausted job counts as a failed allocation. A misconfigured connection or
 * a rejected request fails the session at once, without retries.
 *
 * Unique until processing, keyed on the deployment: a duplicate push while
 * one waits collapses. No `WithoutOverlapping` (slice deviation 1): the
 * Actions re-check the deployment under lock.
 */
final class RequestLease implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use HonoursRetryAfter, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $deploymentId)
    {
        $this->onQueue('game-ops');
    }

    public function uniqueId(): string
    {
        return $this->deploymentId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(ActionDispatcher $dispatcher, ServerProviderResolver $providers): void
    {
        $deployment = Deployment::withoutBrandScope()->find($this->deploymentId);

        if ($deployment === null || $deployment->state !== DeploymentState::Requested) {
            return;
        }

        /** @var MatchSession $session */
        $session = MatchSession::withoutBrandScope()->findOrFail($deployment->match_session_id);
        $system = $dispatcher->as(Actor::system('game-ops:jobs'));
        $connection = BrandConnections::spawnpoint($deployment->brand_id);

        if ($connection === null) {
            $system->dispatch(RecordAllocationFailed::class, $deployment, 'No Spawnpoint connection is configured for this brand.', false);

            return;
        }

        try {
            $lease = $providers->for($connection)->acquire($connection, LeaseRequests::for($session, $deployment));
        } catch (ProviderMisconfigured|ProviderRejected $exception) {
            $system->dispatch(RecordAllocationFailed::class, $deployment, $exception->getMessage(), false);

            return;
        } catch (ProviderUnavailable $exception) {
            if ($this->releaseAfterProvider($exception)) {
                return;
            }

            throw $exception;
        }

        $system->dispatch(RecordLeaseRequested::class, $deployment, $lease);

        if ($lease->phase !== LeasePhase::Pending && $lease->phase !== LeasePhase::Allocating) {
            $system->dispatch(ApplyLeasePhase::class, $deployment->refresh(), $lease);
        }
    }

    /**
     * Spawnpoint stayed unreachable for every try: a failed allocation,
     * which retries with the next key or reaches the desk.
     */
    public function failed(Throwable $exception): void
    {
        $deployment = Deployment::withoutBrandScope()->find($this->deploymentId);

        if ($deployment === null) {
            return;
        }

        // A timed-out POST may still have created the lease, whose id Spawnpoint
        // derives from the key: record it so the failed attempt's lease is
        // returned (404 means there was none) before the next key takes a
        // second server.
        if ($deployment->state === DeploymentState::Requested && $deployment->lease_id === null) {
            $leaseId = LeaseKeys::leaseIdFor(LeaseKeys::idempotencyKeyFor($deployment->match_session_id, $deployment->attempt));
            Deployment::withoutBrandScope()->whereKey($deployment->id)->whereNull('lease_id')->update(['lease_id' => $leaseId]);
            $deployment->refresh();
        }

        $detail = $exception instanceof ProviderUnavailable
            ? 'Spawnpoint could not be reached: '.$exception->getMessage()
            : 'The lease request failed ('.class_basename($exception).').';

        app(ActionDispatcher::class)->as(Actor::system('game-ops:jobs'))->dispatch(RecordAllocationFailed::class, $deployment, $detail);
    }
}
