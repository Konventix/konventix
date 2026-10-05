<?php

declare(strict_types=1);

namespace Konventix\GameOps\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Actions\FlagUnhealthy;
use Konventix\GameOps\Actions\MarkHandlerSeen;
use Konventix\GameOps\Actions\RecordHandlerMiss;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Actions\RenewDeployment;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\RenewsLeases;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Sessions\BrandConnections;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * The one-minute safety net (spec §6.6). A lost webhook costs at most a
 * minute, and silence is noticed:
 *
 * 1. **Liveness.** Probe TMT2 for every live session. A known match is a
 *    sign of life; an unknown one is a miss (two in a row: `handler_lost`).
 *    No sign for `unhealthy_after_minutes` gives `SessionUnhealthy`. Never a
 *    teardown (D-GOP-03).
 * 2. **Lease status.** Read every Spawnpoint deployment that holds, awaits
 *    or is returning a server, and feed the phase to `ApplyLeasePhase`,
 *    exactly as a webhook would. A `releasing` deployment whose lease is
 *    still held gets its `ReleaseLease` queued again, one whose lease is gone
 *    ends: this pass owns the retry of a release the provider could not take.
 * 3. **Renewal.** A lease in use with less than `renew_below_minutes` left
 *    grows to the time used plus the mode's TTL (`renewalTotal()`, where
 *    Task 18 adds the template maximum).
 * 4. **Reclaim.** A session that failed without ever going live gives its
 *    server back after `reclaim_after_minutes`.
 *
 * External calls happen here, outside every transaction; Actions record the
 * answers. Gated per brand, run in the brand's context, one row's failure
 * reported and skipped. The Spawnpoint list resync is `game-ops:resync`
 * (slice 3).
 */
final class ReconcileCommand extends Command
{
    protected $signature = 'game-ops:reconcile';

    protected $description = 'Probe live matches, read lease phases, renew leases running out and reclaim servers of stuck sessions.';

    /** @var array<string, bool> brand ULID => module on, per run */
    private array $active = [];

    public function handle(ActionDispatcher $dispatcher, ServerProviderResolver $providers, MatchHandlerResolver $handlers, ModuleGate $gate, BrandContext $brands): int
    {
        $now = CarbonImmutable::now();
        $system = $dispatcher->as(Actor::system('game-ops:reconcile'));
        $this->active = [];

        $this->eachActive($gate, $brands, $this->liveSessions(), fn (MatchSession $session) => $this->probe($system, $handlers, $session, $now));
        $this->eachActive($gate, $brands, $this->heldDeployments(), fn (Deployment $deployment) => $this->readLease($system, $providers, $deployment));
        $this->eachActive($gate, $brands, $this->expiringDeployments($now), fn (Deployment $deployment) => $this->renew($system, $providers, $deployment, $now));
        $this->eachActive($gate, $brands, $this->stuckSessions($now), fn (MatchSession $session) => $this->reclaim($system, $session));

        return self::SUCCESS;
    }

    private function probe(ActionDispatcher $system, MatchHandlerResolver $handlers, MatchSession $session, CarbonImmutable $now): void
    {
        $tmt2 = BrandConnections::tmt2($session->brand_id);

        if ($tmt2 !== null && $session->handler_match_id !== null) {
            try {
                $state = $handlers->forSession($session)->state($tmt2, $session->handler_match_id);

                if ($state->known) {
                    $system->dispatch(MarkHandlerSeen::class, $session, $now);
                } else {
                    $system->dispatch(RecordHandlerMiss::class, $session);
                }
            } catch (HandlerUnavailable|HandlerRejected) {
                // No answer is no sign; the threshold below decides.
            }
        }

        $session->refresh();
        $threshold = $now->subMinutes((int) config('game-ops.unhealthy_after_minutes', 10));
        $lastSeen = $session->last_handler_seen_at ?? $session->live_at;

        if ($session->state === MatchSessionState::Live && $session->unhealthy_since === null && $lastSeen !== null && $lastSeen->lessThan($threshold)) {
            $system->dispatch(FlagUnhealthy::class, $session);
        }
    }

    private function readLease(ActionDispatcher $system, ServerProviderResolver $providers, Deployment $deployment): void
    {
        $connection = BrandConnections::spawnpoint($deployment->brand_id);

        if ($connection === null) {
            return;
        }

        try {
            $lease = $providers->for($connection)->status($connection, (string) $deployment->lease_id);
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected $exception) {
            Log::warning('GameOps could not read a lease during reconcile.', ['deployment_id' => $deployment->id, 'problem' => $exception->getMessage()]);

            return;
        }

        $system->dispatch(ApplyLeasePhase::class, $deployment, $lease);
    }

    private function renew(ActionDispatcher $system, ServerProviderResolver $providers, Deployment $deployment, CarbonImmutable $now): void
    {
        $connection = BrandConnections::spawnpoint($deployment->brand_id);
        $session = MatchSession::withoutBrandScope()->find($deployment->match_session_id);

        if ($connection === null || $session === null || $deployment->allocated_at === null) {
            return;
        }

        $provider = $providers->for($connection);

        if (! $provider instanceof RenewsLeases) {
            return;
        }

        /** @var GameMode $mode */
        $mode = GameMode::withoutBrandScope()->findOrFail($session->game_mode_id);

        try {
            $renewed = $provider->renew($connection, (string) $deployment->lease_id, $this->renewalTotal($deployment, $mode, $now));
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected $exception) {
            Log::warning('GameOps could not renew a lease.', ['deployment_id' => $deployment->id, 'problem' => $exception->getMessage()]);

            return;
        }

        $system->dispatch(RenewDeployment::class, $deployment, $renewed);
    }

    /**
     * The new total TTL, counted from allocation (spec §6.6): the time the
     * server has run plus the mode's TTL. Task 18 caps this at the template's
     * `maxTTLSeconds` here, and must then stop renewing a lease that already
     * sits at its cap, or this pass would ask every minute.
     */
    private function renewalTotal(Deployment $deployment, GameMode $mode, CarbonImmutable $now): int
    {
        return ($now->getTimestamp() - (int) $deployment->allocated_at?->getTimestamp()) + $mode->ttl_seconds;
    }

    private function reclaim(ActionDispatcher $system, MatchSession $session): void
    {
        $current = $session->currentDeployment();

        if ($current !== null) {
            $system->dispatch(ReleaseDeployment::class, $current);
        }
    }

    /**
     * @return iterable<MatchSession>
     */
    private function liveSessions(): iterable
    {
        return MatchSession::withoutBrandScope()->where('state', MatchSessionState::Live)->lazyById();
    }

    /**
     * @return iterable<Deployment>
     */
    private function heldDeployments(): iterable
    {
        return Deployment::withoutBrandScope()
            ->where('provider', DeploymentProvider::Spawnpoint)
            ->whereNotNull('lease_id')
            ->whereIn('state', [DeploymentState::Allocating, DeploymentState::Ready, DeploymentState::InUse, DeploymentState::Releasing])
            ->lazyById();
    }

    /**
     * @return iterable<Deployment>
     */
    private function expiringDeployments(CarbonImmutable $now): iterable
    {
        return Deployment::withoutBrandScope()
            ->where('provider', DeploymentProvider::Spawnpoint)
            ->where('state', DeploymentState::InUse)
            ->whereNotNull('lease_id')
            ->where('expires_at', '<=', $now->addMinutes((int) config('game-ops.renew_below_minutes', 30)))
            ->lazyById();
    }

    /**
     * Failed before ever going live, past the grace period, and still
     * holding or awaiting a server (the sub-select keeps the pass from
     * re-reading every old failure forever).
     *
     * @return iterable<MatchSession>
     */
    private function stuckSessions(CarbonImmutable $now): iterable
    {
        return MatchSession::withoutBrandScope()
            ->where('state', MatchSessionState::Failed)
            ->whereNull('live_at')
            ->where('failed_at', '<=', $now->subMinutes((int) config('game-ops.reclaim_after_minutes', 30)))
            ->whereIn('id', Deployment::withoutBrandScope()
                ->whereIn('state', [DeploymentState::Requested, DeploymentState::Allocating, DeploymentState::Ready, DeploymentState::InUse])
                ->select('match_session_id'))
            ->lazyById();
    }

    /**
     * @template T of MatchSession|Deployment
     *
     * @param  iterable<T>  $rows
     * @param  callable(T): mixed  $callback
     */
    private function eachActive(ModuleGate $gate, BrandContext $brands, iterable $rows, callable $callback): void
    {
        foreach ($rows as $row) {
            $brandId = $row->brand_id;

            if (! ($this->active[$brandId] ??= $gate->isActiveForBrand(GameOpsServiceProvider::moduleName(), $brandId))) {
                continue;
            }

            try {
                $brand = Brand::query()->find($brandId);
                $brand === null ? $callback($row) : $brands->withBrand($brand, fn () => $callback($row));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
