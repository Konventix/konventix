<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Jobs\Concerns\HonoursRetryAfter;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Sessions\BrandConnections;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * "This lease changed" (Spawnpoint guide §6): the webhook's only meaning.
 * Reads the lease as it is now and hands the phase to `ApplyLeasePhase`;
 * an unreachable Spawnpoint is retried, and the next reconcile tick looks
 * again anyway.
 */
final class HandleLeaseChanged implements ShouldBeUniqueUntilProcessing, ShouldQueue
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

        if ($deployment === null || $deployment->provider === DeploymentProvider::Manual) {
            return;
        }

        // A webhook that outran the 202 (Review Focus 2): the lease id lands
        // with RecordLeaseRequested a moment later. Look again in five
        // seconds, until the attempts are used up; a deployment that never gets
        // one is left quietly to the reconcile and resync (no failed job).
        if ($deployment->lease_id === null) {
            if ($deployment->state === DeploymentState::Requested && $this->attempts() < $this->tries) {
                $this->release(5);
            }

            return;
        }

        $connection = BrandConnections::spawnpoint($deployment->brand_id);

        if ($connection === null) {
            return;
        }

        try {
            $lease = $providers->for($connection)->status($connection, $deployment->lease_id);
        } catch (ProviderMisconfigured|ProviderRejected $exception) {
            Log::warning('GameOps could not read a Spawnpoint lease.', ['deployment_id' => $deployment->id, 'problem' => $exception->getMessage()]);

            return;
        } catch (ProviderUnavailable $exception) {
            if ($this->releaseAfterProvider($exception)) {
                return;
            }

            throw $exception;
        }

        $dispatcher->as(Actor::system('game-ops:jobs'))->dispatch(ApplyLeasePhase::class, $deployment, $lease);
    }
}
