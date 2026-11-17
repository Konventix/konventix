<?php

declare(strict_types=1);

namespace Konventix\GameOps\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Actions\PruneServerSamples;
use Konventix\GameOps\Actions\PruneWebhookReceipts;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Servers\Lease;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\ServerProvider;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointWebhookInbox;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * The resync (spec §6.6, guide §7), every five minutes, per brand with
 * GameOps on and a Spawnpoint connection. It lists every lease labelled
 * `konventix.brand-id=<brand>` and reconciles both ways:
 *
 * - A lease with a deployment that is not finished: the listed phase goes
 *   through `ApplyLeasePhase`, exactly as a webhook would.
 * - A live (Pending, Allocating, Ready) lease whose deployment is finished,
 *   or that no deployment owns, is released. Exception: a lease the pending
 *   deployment of its own session is about to record (the 202 is still on
 *   its way back) is left alone; the webhook inbox owns that derivation.
 * - A lease that does not carry this brand's label is never touched.
 * - A deployment that held a server before the listing began, but whose
 *   lease is not in the list, is confirmed with a status read of the lease
 *   itself: only Spawnpoint's own "lease not found" makes it gone
 *   (`ApplyLeasePhase` with null), a lease that still answers goes through
 *   its phase. Any other 404 is left to the reconcile's two-tick count (C2).
 *
 * The listing is complete or it throws (`leasesLabelled()` pages to the end
 * or fails), so a brand whose list could not be read is skipped whole and
 * never judged on half an answer. Then the old webhook receipts and server
 * status samples (#760) are pruned.
 * One brand failing (Spawnpoint down, credentials wrong) is reported and
 * skipped; the others still run. A separate command from `game-ops:reconcile`
 * so the two schedules never share a mutex. Per-deployment status, renewal
 * and reclaim stay with the reconcile.
 */
final class ResyncCommand extends Command
{
    protected $signature = 'game-ops:resync';

    protected $description = 'Reconcile every GameOps deployment with the leases Spawnpoint lists, release strangers, prune old webhook receipts and server samples.';

    public function handle(ActionDispatcher $dispatcher, ServerProviderResolver $providers, SpawnpointWebhookInbox $inbox, ModuleGate $gate, BrandContext $brands): int
    {
        $system = $dispatcher->as(Actor::system('game-ops:resync'));
        $connections = GameOpsConnection::withoutBrandScope()->where('kind', ConnectionKind::Spawnpoint->value)->lazyById();

        foreach ($connections as $connection) {
            $brandId = (string) $connection->brand_id;

            try {
                if (! $gate->isActiveForBrand(GameOpsServiceProvider::moduleName(), $brandId)) {
                    continue;
                }

                $brands->withBrand(Brand::query()->findOrFail($brandId), fn () => $this->resync($connection, $providers, $inbox, $system));
            } catch (Throwable $exception) {
                report($exception);
                $this->warn("Resync skipped brand {$brandId}: {$exception->getMessage()}");
            }
        }

        $pruned = $system->dispatch(PruneWebhookReceipts::class);
        $samples = $system->dispatch(PruneServerSamples::class);
        $this->info("Resync done, {$pruned} old webhook receipt(s) and {$samples} old server sample(s) pruned.");

        return self::SUCCESS;
    }

    private function resync(GameOpsConnection $connection, ServerProviderResolver $providers, SpawnpointWebhookInbox $inbox, ActionDispatcher $system): void
    {
        $brandId = (string) $connection->brand_id;
        $provider = $providers->for($connection);

        // Taken before the listing: a lease recorded after it began may
        // legitimately be missing from the list, one recorded before it may not.
        $holding = Deployment::withoutBrandScope()
            ->forBrand($brandId)
            ->where('provider', DeploymentProvider::Spawnpoint->value)
            ->whereNotNull('lease_id')
            ->whereIn('state', [DeploymentState::Allocating->value, DeploymentState::Ready->value, DeploymentState::InUse->value])
            ->get();

        $listed = [];

        foreach ($provider->leasesLabelled($connection, 'konventix.brand-id', $brandId) as $lease) {
            $listed[$lease->id] = true;
            $this->reconcileLease($connection, $provider, $inbox, $system, $brandId, $lease);
        }

        foreach ($holding as $deployment) {
            if (! isset($listed[$deployment->lease_id])) {
                $this->confirmMissing($connection, $provider, $system, $deployment);
            }
        }
    }

    /**
     * One list that lacks a lease is one observation. Only Spawnpoint's own
     * 404 on the lease itself (`status()` null) proves it gone; a lease that
     * still answers goes through the phase it reports, like any other read.
     * An unconfirmed 404 (`LeaseUnconfirmed`, a `ProviderUnavailable`) is
     * logged and skipped: the same read is no second witness (C2).
     */
    private function confirmMissing(GameOpsConnection $connection, ServerProvider $provider, ActionDispatcher $system, Deployment $deployment): void
    {
        try {
            $lease = $provider->status($connection, (string) $deployment->lease_id);
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected $exception) {
            Log::warning('GameOps could not confirm a lease missing from the list during resync.', ['deployment_id' => $deployment->id, 'problem' => $exception->getMessage()]);

            return;
        }

        $system->dispatch(ApplyLeasePhase::class, $deployment, $lease);
    }

    private function reconcileLease(GameOpsConnection $connection, ServerProvider $provider, SpawnpointWebhookInbox $inbox, ActionDispatcher $system, string $brandId, Lease $lease): void
    {
        // The server-side label filter is not trusted with a destructive call:
        // a lease of another brand (or without the label) is never touched.
        if (($lease->labels['konventix.brand-id'] ?? null) !== $brandId) {
            Log::warning('GameOps skipped a listed lease that does not carry this brand\'s label during resync.', ['lease_id' => $lease->id]);

            return;
        }

        $target = $inbox->deploymentFor($brandId, $lease->id, $lease->labels);

        // The pending deployment of its own session: the 202 is still being recorded.
        if ($target !== null && $target->deployment->state === DeploymentState::Requested && $target->deployment->lease_id === null) {
            return;
        }

        if ($target !== null && ! $target->deployment->state->isTerminal()) {
            $system->dispatch(ApplyLeasePhase::class, $target->deployment, $lease);

            return;
        }

        if ($lease->phase->isTerminal()) {
            return;
        }

        try {
            $provider->release($connection, $lease->id);
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected $exception) {
            Log::warning('GameOps could not release a stray lease during resync.', ['lease_id' => $lease->id, 'problem' => $exception->getMessage()]);
        }
    }
}
