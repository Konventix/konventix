<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\RecordDeploymentReleased;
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
use Throwable;

/**
 * `DELETE /v1/leases/{id}` (spec §6), always safe to repeat: 202, 204 and
 * 404 all mean done. A `releasing` deployment then ends `released`; a
 * `failed` one only had its lease record removed. A connection that cannot
 * be used any more is logged and the deployment still ends: Spawnpoint's TTL
 * returns the server, and a release stuck forever would hide that.
 */
final class ReleaseLease implements ShouldBeUniqueUntilProcessing, ShouldQueue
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

        if ($deployment === null || $deployment->lease_id === null) {
            return;
        }

        $connection = BrandConnections::spawnpoint($deployment->brand_id);

        if ($connection !== null) {
            try {
                $providers->for($connection)->release($connection, $deployment->lease_id);
            } catch (ProviderMisconfigured|ProviderRejected $exception) {
                Log::warning('GameOps could not return a Spawnpoint lease; its TTL will.', [
                    'deployment_id' => $deployment->id,
                    'lease_id' => $deployment->lease_id,
                    'problem' => $exception->getMessage(),
                ]);
            } catch (ProviderUnavailable $exception) {
                if ($this->releaseAfterProvider($exception)) {
                    return;
                }

                throw $exception;
            }
        }

        if ($deployment->state === DeploymentState::Releasing) {
            $dispatcher->as(Actor::system('game-ops:jobs'))->dispatch(RecordDeploymentReleased::class, $deployment, DeploymentState::Released);
        }
    }

    /**
     * Spawnpoint stayed unreachable for every try. The lease's own TTL
     * returns the server, so a `releasing` deployment ends here instead of
     * waiting forever for a release that nothing repeats.
     */
    public function failed(Throwable $exception): void
    {
        $deployment = Deployment::withoutBrandScope()->find($this->deploymentId);

        if ($deployment === null || $deployment->state !== DeploymentState::Releasing) {
            return;
        }

        Log::warning('GameOps could not return a Spawnpoint lease in time; its TTL will.', [
            'deployment_id' => $deployment->id,
            'lease_id' => $deployment->lease_id,
            'problem' => $exception->getMessage(),
        ]);

        app(ActionDispatcher::class)->as(Actor::system('game-ops:jobs'))->dispatch(RecordDeploymentReleased::class, $deployment, DeploymentState::Released);
    }
}
