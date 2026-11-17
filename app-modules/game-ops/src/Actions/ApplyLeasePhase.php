<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Jobs\ReleaseLease;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\Lease;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The single place a lease phase changes GameOps state (spec §6.2–6.6).
 * Webhooks (slice 3), the reconcile tick and `RequestLease` all end here,
 * with whatever phase they found: Spawnpoint delivers only the current phase,
 * at least once, unordered (its guide §6), so every branch is idempotent and
 * judged against the rows as they are now.
 *
 * - `null` (Spawnpoint's own "lease not found", or two unconfirmed 404s in
 *   a row, `RecordLeaseMiss`): `releasing` → released; a server in use →
 *   live match to the desk, as `expired` only once the stored `expires_at`
 *   has passed and as a lost server before it (C2, RUN-02); still
 *   allocating → a failed allocation.
 * - `Pending`/`Allocating`: `requested` → `allocating`.
 * - `Ready`: the endpoint and expiry are kept. The session's current
 *   deployment of a provisioning session moves it to `configuring`. A lease
 *   for a terminal session or a deployment that is no longer current is
 *   released, never configured (Review Focus 2).
 * - `Released`/`Expired`/`Failed` for a server that was never ready
 *   (`requested`/`allocating`): a failed allocation, `RecordAllocationFailed`.
 * - `Released`/`Expired`, and `Failed` for a server already `ready` or
 *   `in_use` (a lost server, Spawnpoint guide §4.6) or `releasing`: the deployment ends
 *   (`DeploymentDestroyed`). If a configuring or live match ran on it, its
 *   TMT2 match is stopped by `AbortHandlerMatch` after commit and the session
 *   goes to the desk: `lease_expired` for an expired lease, `server_lost`
 *   otherwise. The lease record is removed by `ReleaseLease`.
 *
 * A lease seen for a deployment already terminal or `releasing` goes back
 * again, so a lost release is repaired by the next look.
 */
final class ApplyLeasePhase implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment, ?Lease $lease): void
    {
        DB::transaction(function () use ($deployment, $lease): void {
            [$session, $deployment] = $this->lockDeployment($deployment);

            // A server GameOps holds as a row has no lease phase (A5, #783).
            if (! $deployment->provider->holdsLeases()) {
                return;
            }

            if ($lease !== null) {
                $this->record($deployment, $lease);
            }

            $leaseHeld = $lease !== null && ! $lease->phase->isTerminal();

            if ($deployment->state->isTerminal() || ($deployment->state === DeploymentState::Releasing && $leaseHeld)) {
                $deployment->save();

                if ($leaseHeld) {
                    ReleaseLease::dispatch($deployment->id)->afterCommit();
                }

                return;
            }

            $deployment->save();

            if ($lease === null) {
                $this->vanished($session, $deployment);

                return;
            }

            match ($lease->phase) {
                LeasePhase::Pending, LeasePhase::Allocating => $this->allocating($deployment),
                LeasePhase::Ready => $this->ready($session, $deployment),
                LeasePhase::Released => $this->gone($session, $deployment, DeploymentState::Released, 'The lease was released before a server was ready.'),
                LeasePhase::Expired => $this->gone($session, $deployment, DeploymentState::Expired, 'The lease expired before a server was ready.'),
                LeasePhase::Failed => $this->gone($session, $deployment, DeploymentState::Failed, $lease->message ?? 'Spawnpoint could not allocate a server in time.'),
            };
        });
    }

    private function record(Deployment $deployment, Lease $lease): void
    {
        $deployment->lease_id ??= $lease->id;
        // The lease answered: an unconfirmed 404 before it was no sign (C2).
        $deployment->lease_misses = 0;

        if ($lease->endpoint !== null) {
            $deployment->forceFill([
                'host' => $lease->endpoint->host,
                'port' => $lease->endpoint->port,
                'tv_port' => $lease->endpoint->tvPort,
            ]);
        }

        if ($lease->allocatedAt !== null) {
            $deployment->allocated_at = $lease->allocatedAt;
        }

        if ($lease->expiresAt !== null) {
            $deployment->expires_at = $lease->expiresAt;
        }
    }

    private function allocating(Deployment $deployment): void
    {
        if ($deployment->state === DeploymentState::Requested) {
            $deployment->forceFill(['state' => DeploymentState::Allocating])->save();
        }
    }

    private function ready(MatchSession $session, Deployment $deployment): void
    {
        if ($deployment->state === DeploymentState::Requested || $deployment->state === DeploymentState::Allocating) {
            $deployment->forceFill(['state' => DeploymentState::Ready])->save();
        }

        $isCurrent = $session->currentDeployment()?->is($deployment) ?? false;

        if (! $isCurrent || $session->state->isTerminal()) {
            app(ReleaseDeployment::class)->handle($deployment);

            return;
        }

        if ($session->state === MatchSessionState::Provisioning) {
            SessionTransitions::move($session, MatchSessionState::Configuring);
            $session->save();
            ConfigureMatch::dispatch($session->id)->afterCommit();
        }
    }

    /**
     * The lease ended in Spawnpoint (`Released`, `Expired`, `Failed`). A
     * deployment that never got its server is a failed allocation (retry or
     * the desk, no `DeploymentDestroyed` for a server nobody was given); one
     * that held a server, or that was being returned, ends through `ended()`.
     * A deployment being returned that Spawnpoint reports `Failed` was asked
     * to go: it ends `released`, not `failed`.
     */
    private function gone(MatchSession $session, Deployment $deployment, DeploymentState $final, string $detail): void
    {
        if (in_array($deployment->state, [DeploymentState::Requested, DeploymentState::Allocating], true)) {
            app(RecordAllocationFailed::class)->handle($deployment, $detail);

            return;
        }

        $this->ended($session, $deployment, $deployment->state === DeploymentState::Releasing && $final === DeploymentState::Failed ? DeploymentState::Released : $final);
    }

    private function ended(MatchSession $session, Deployment $deployment, DeploymentState $final): void
    {
        $wasCurrent = $session->currentDeployment()?->is($deployment) ?? false;

        app(RecordDeploymentReleased::class)->handle($deployment, $final);

        if ($final !== DeploymentState::Released && $deployment->lease_id !== null) {
            ReleaseLease::dispatch($deployment->id)->afterCommit();
        }

        if (! $wasCurrent || ! in_array($session->state, [MatchSessionState::Live, MatchSessionState::Configuring], true)) {
            return;
        }

        if ($session->handler_match_id !== null) {
            AbortHandlerMatch::dispatch($session->id, $session->handler_match_id)->afterCommit();
        }

        [$reason, $detail] = match ($final) {
            DeploymentState::Expired => [FailureReason::LeaseExpired, 'The server lease ran out.'],
            DeploymentState::Failed => [FailureReason::ServerLost, 'Spawnpoint lost the server.'],
            default => [FailureReason::ServerLost, 'The server was released outside Konventix.'],
        };

        app(FailSession::class)->handle($session, $reason, $detail);
    }

    /**
     * The lease no longer exists. A server that was handed out is `expired`
     * only once its stored `expires_at` has passed; before that, the lease
     * went for another reason and the server counts as lost (`failed`,
     * `server_lost`, C2). Without a stored expiry it stays `expired`, as
     * before.
     */
    private function vanished(MatchSession $session, Deployment $deployment): void
    {
        $beforeExpiry = $deployment->expires_at?->isFuture() ?? false;

        match ($deployment->state) {
            DeploymentState::Releasing => app(RecordDeploymentReleased::class)->handle($deployment, DeploymentState::Released),
            DeploymentState::Ready, DeploymentState::InUse => $this->ended($session, $deployment, $beforeExpiry ? DeploymentState::Failed : DeploymentState::Expired),
            default => app(RecordAllocationFailed::class)->handle($deployment, 'The lease no longer exists.'),
        };
    }
}
