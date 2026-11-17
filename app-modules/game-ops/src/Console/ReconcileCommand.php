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
use Konventix\GameOps\Actions\RecordHandlerReport;
use Konventix\GameOps\Actions\RecordLeaseMiss;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Actions\RenewDeployment;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandler;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Servers\LeaseUnconfirmed;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\RenewsLeases;
use Konventix\GameOps\Servers\ServerProvider;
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
 * 1. **Lease status.** Read every Spawnpoint deployment that holds, awaits
 *    or is returning a server, and feed the phase to `ApplyLeasePhase`,
 *    exactly as a webhook would. A `releasing` deployment whose lease is
 *    still held gets its `ReleaseLease` queued again, one whose lease is gone
 *    ends: this pass owns the retry of a release the provider could not take.
 *    A 404 that is not Spawnpoint's own "lease not found" is counted
 *    (`RecordLeaseMiss`): gone only on the second tick in a row (C2).
 * 2. **Renewal.** A lease in use with less than `renew_below_minutes` left
 *    grows to the time used plus the mode's TTL, capped at the template's
 *    `maxTTLSeconds`. A lease already at the cap is not asked again.
 * 3. **Reclaim.** A session that failed without ever going live gives its
 *    server back after `reclaim_after_minutes`.
 * 4. **Resume** (#422). A lost job is pushed again after
 *    `resume_after_minutes`: `RequestLease` for a `requested` deployment with
 *    no lease id of a `provisioning` session, `ConfigureMatch` for a
 *    `configuring` session with a `ready` deployment.
 * 5. **Liveness**, last so that a slow TMT2 cannot delay the passes above
 *    (#424). Probe TMT2 for every live session. A known match that is
 *    still running is a sign of life; one TMT2 lists as `FINISHED` or
 *    stopped is not (its MATCH_END/MATCH_STOP was lost), and a finished
 *    one's result is read and recorded like the lost webhook (D-GOP-34); an
 *    unknown one is a miss (two in a row: `handler_lost`).
 *    No sign for `unhealthy_after_minutes` gives `SessionUnhealthy`. Never a
 *    teardown (D-GOP-03).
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

    /** The least extra lifetime a renewal call may be worth. */
    private const RENEWAL_MIN_GAIN_SECONDS = 120;

    /** @var array<string, bool> brand ULID => module on, per run */
    private array $active = [];

    public function handle(ActionDispatcher $dispatcher, ServerProviderResolver $providers, MatchHandlerResolver $handlers, ModuleGate $gate, BrandContext $brands): int
    {
        $now = CarbonImmutable::now();
        $system = $dispatcher->as(Actor::system('game-ops:reconcile'));
        $this->active = [];

        $this->eachActive($gate, $brands, $this->heldDeployments(), fn (Deployment $deployment) => $this->readLease($system, $providers, $deployment));
        $this->eachActive($gate, $brands, $this->expiringDeployments($now), fn (Deployment $deployment) => $this->renew($system, $providers, $deployment, $now));
        $this->eachActive($gate, $brands, $this->stuckSessions($now), fn (MatchSession $session) => $this->reclaim($system, $session));
        $this->eachActive($gate, $brands, $this->stalledLeaseRequests($now), fn (Deployment $deployment) => RequestLease::dispatch($deployment->id));
        $this->eachActive($gate, $brands, $this->stalledConfigurations($now), fn (MatchSession $session) => ConfigureMatch::dispatch($session->id));
        // Last: TMT2 probes are the slow, outage-prone calls (#424); a long
        // outage there must not delay the Spawnpoint work above by a minute.
        $this->eachActive($gate, $brands, $this->liveSessions(), fn (MatchSession $session) => $this->probe($system, $handlers, $session, $now));

        return self::SUCCESS;
    }

    private function probe(ActionDispatcher $system, MatchHandlerResolver $handlers, MatchSession $session, CarbonImmutable $now): void
    {
        $handler = $handlers->forSession($session);
        $tmt2 = $handler === null ? null : BrandConnections::of($session->brand_id, $handler->connectionKind());

        if ($tmt2 !== null && $session->handler_match_id !== null) {
            try {
                $state = $handler->state($tmt2, $session->handler_match_id);

                if ($state->isSignOfLife()) {
                    $system->dispatch(MarkHandlerSeen::class, $session, $now);
                } elseif (! $state->known) {
                    $system->dispatch(RecordHandlerMiss::class, $session);
                } elseif ($state->finished) {
                    $this->readResult($system, $handler, $tmt2, $session);
                }
                // A finished or stopped match TMT2 still lists is no sign of
                // life: the MATCH_END or MATCH_STOP that should have moved the
                // session on was lost. A finished one's result is read above
                // (D-GOP-34); whatever stays live, the threshold below hands
                // to the desk.
            } catch (HandlerUnavailable) {
                // No answer is no sign; the threshold below decides.
            } catch (HandlerRejected $exception) {
                // Same, but a refusal is a configuration problem worth a line.
                Log::warning('The match handler refused a liveness probe during reconcile.', ['session_id' => $session->id, 'problem' => $exception->getMessage()]);
            }
        }

        $session->refresh();
        $threshold = $now->subMinutes((int) config('game-ops.unhealthy_after_minutes', 10));
        $lastSeen = $session->last_handler_seen_at ?? $session->live_at;

        if ($session->state === MatchSessionState::Live && $session->unhealthy_since === null && $lastSeen !== null && $lastSeen->lessThan($threshold)) {
            $system->dispatch(FlagUnhealthy::class, $session);
        }
    }

    /**
     * The match is over in the handler, but its MATCH_END never arrived
     * (D-GOP-34, RUN-05): read the result and record it on the webhook's own
     * path, `RecordHandlerReport`, which ends the session once however often
     * the result arrives (a late webhook re-reports it, nothing more). A
     * result whose sides are not the session's is not recorded.
     */
    private function readResult(ActionDispatcher $system, MatchHandler $handler, GameOpsConnection $connection, MatchSession $session): void
    {
        if (is_array($session->result) && isset($session->result['scores'])) {
            return;
        }

        $report = $handler->result($connection, (string) $session->handler_match_id);

        if ($report === null) {
            return;
        }

        $sides = array_map(strval(...), array_column($session->sides, 'entrant_id'));
        $reported = array_map(strval(...), array_keys($report->scores));
        sort($sides);
        sort($reported);

        if ($sides !== $reported || ($report->winnerEntrantId !== null && ! in_array($report->winnerEntrantId, $sides, true))) {
            Log::warning('GameOps read a finished match whose sides are not the session\'s, and did not record it.', ['session_id' => $session->id]);

            return;
        }

        $system->dispatch(RecordHandlerReport::class, $session, $report);
    }

    private function readLease(ActionDispatcher $system, ServerProviderResolver $providers, Deployment $deployment): void
    {
        $connection = BrandConnections::spawnpoint($deployment->brand_id);

        if ($connection === null) {
            return;
        }

        try {
            $lease = $providers->for($connection)->status($connection, (string) $deployment->lease_id);
        } catch (LeaseUnconfirmed $exception) {
            // A 404 not in Spawnpoint's words: one observation, never proof
            // (C2). Two ticks in a row and the lease counts as gone.
            Log::warning('GameOps read a lease as not found, but not from Spawnpoint itself, during reconcile.', ['deployment_id' => $deployment->id, 'problem' => $exception->getMessage()]);
            $system->dispatch(RecordLeaseMiss::class, $deployment);

            return;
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
        $total = $this->renewalTotal($deployment, $mode, $now);
        $max = $this->templateMaximum($provider, $connection, $mode->spawnpoint_template);

        if ($max !== null) {
            $total = min($total, $max);
        }

        // A renewal must buy real time. A mode TTL under the renewal window
        // would otherwise ask every minute for a minute more, and a lease
        // already at the template's cap (the total above is then the TTL it
        // holds) must not be asked at all.
        if ($deployment->expires_at !== null && $deployment->allocated_at->addSeconds($total)->lessThanOrEqualTo($deployment->expires_at->addSeconds(self::RENEWAL_MIN_GAIN_SECONDS))) {
            return;
        }

        try {
            $renewed = $provider->renew($connection, (string) $deployment->lease_id, $total);
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected $exception) {
            Log::warning('GameOps could not renew a lease.', ['deployment_id' => $deployment->id, 'problem' => $exception->getMessage()]);

            return;
        }

        $system->dispatch(RenewDeployment::class, $deployment, $renewed);
    }

    /**
     * The new total TTL, counted from allocation (spec §6.6): the time the
     * server has run plus the mode's TTL, before the template's cap
     * (`templateMaximum()`, applied in `renew()` next to the no-gain guard).
     */
    private function renewalTotal(Deployment $deployment, GameMode $mode, CarbonImmutable $now): int
    {
        return ($now->getTimestamp() - (int) $deployment->allocated_at?->getTimestamp()) + $mode->ttl_seconds;
    }

    /**
     * Spec §6.6: a renewal never asks for more than the template allows
     * (Spawnpoint answers 422 `ttl-exceeds-max` instead of capping). The
     * driver caches the template list for ten minutes. Unknown template or
     * no answer: no cap, and Spawnpoint's own answer decides.
     */
    private function templateMaximum(ServerProvider $provider, GameOpsConnection $connection, string $template): ?int
    {
        try {
            foreach ($provider->templates($connection) as $info) {
                if ($info->name === $template && $info->maxTtlSeconds > 0) {
                    return $info->maxTtlSeconds;
                }
            }
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected) {
            return null;
        }

        return null;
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
     * A lease request that never reached Spawnpoint (#422): the deployment is
     * still `requested` with no lease id, its session still `provisioning`,
     * and `resume_after_minutes` have passed — the `RequestLease` job was lost
     * (Valkey flush, killed worker). Pushing it again is safe: Spawnpoint
     * derives the lease from the attempt's idempotency key, the job is unique
     * until processing, and it re-reads the deployment before it calls out.
     *
     * @return iterable<Deployment>
     */
    private function stalledLeaseRequests(CarbonImmutable $now): iterable
    {
        return Deployment::withoutBrandScope()
            ->where('provider', DeploymentProvider::Spawnpoint)
            ->where('state', DeploymentState::Requested)
            ->whereNull('lease_id')
            ->where('created_at', '<=', $now->subMinutes($this->resumeAfterMinutes()))
            ->whereIn('match_session_id', MatchSession::withoutBrandScope()
                ->where('state', MatchSessionState::Provisioning)
                ->select('id'))
            ->lazyById();
    }

    /**
     * A configure that never ran (#422): the session is `configuring` with a
     * `ready` deployment, untouched for `resume_after_minutes`. `ConfigureMatch`
     * holds a per-session `WithoutOverlapping`, so a push that races a running
     * attempt is dropped instead of making a second TMT2 match.
     *
     * @return iterable<MatchSession>
     */
    private function stalledConfigurations(CarbonImmutable $now): iterable
    {
        return MatchSession::withoutBrandScope()
            ->where('state', MatchSessionState::Configuring)
            ->where('updated_at', '<=', $now->subMinutes($this->resumeAfterMinutes()))
            ->whereIn('id', Deployment::withoutBrandScope()
                ->where('state', DeploymentState::Ready)
                ->select('match_session_id'))
            ->lazyById();
    }

    private function resumeAfterMinutes(): int
    {
        return max(1, (int) config('game-ops.resume_after_minutes', 10));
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

            try {
                if (! ($this->active[$brandId] ??= $gate->isActiveForBrand(GameOpsServiceProvider::moduleName(), $brandId))) {
                    continue;
                }

                $brands->withBrand(Brand::query()->findOrFail($brandId), fn () => $callback($row));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
