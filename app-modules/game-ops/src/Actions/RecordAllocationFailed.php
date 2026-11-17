<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Jobs\ReleaseLease;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Models\Deployment;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * No server came (spec §6.2 step 6, D-GOP-02). The deployment ends
 * `failed` and its lease record is cleaned up; then, while the current
 * provisioning cycle has retries left (2, after 30 s and 2 min) and the
 * failure is retryable, the next attempt starts with a fresh idempotency
 * key; otherwise the session goes to the desk with `provisioning_failed`.
 * A failure of a deployment that is no longer the session's current one
 * (cancelled, replaced by a manual server) changes nothing else.
 *
 * Not in the plan's contract list: the retry-or-fail step needs one owner
 * that both `ApplyLeasePhase` (phase `Failed`) and `RequestLease`
 * (exhausted, misconfigured) call.
 */
final class RecordAllocationFailed implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment, ?string $detail = null, bool $retryable = true): void
    {
        DB::transaction(function () use ($deployment, $detail, $retryable): void {
            [$session, $deployment] = $this->lockDeployment($deployment);

            if ($deployment->state->isTerminal()) {
                return;
            }

            $wasCurrent = $session->currentDeployment()?->is($deployment) ?? false;

            $deployment->forceFill([
                'state' => DeploymentState::Failed,
                'failure_detail' => Str::limit($detail ?? 'No server could be allocated.', 250),
            ])->save();

            if ($deployment->lease_id !== null) {
                ReleaseLease::dispatch($deployment->id)->afterCommit();
            }

            if (! $wasCurrent || $session->state !== MatchSessionState::Provisioning) {
                return;
            }

            $retries = (int) config('game-ops.acquire_retries', 2);

            // Only a lease can fail to arrive and be asked for again; a server
            // GameOps holds as a row is never requested asynchronously.
            if ($retryable && $deployment->provider->holdsLeases() && $session->allocation_failures < $retries) {
                $session->forceFill([
                    'allocation_failures' => $session->allocation_failures + 1,
                    'attempt' => $session->attempt + 1,
                ])->save();

                $next = new Deployment;
                $next->forceFill([
                    'brand_id' => $session->brand_id,
                    'match_session_id' => $session->id,
                    'provider' => $deployment->provider,
                    'attempt' => $session->attempt,
                    'state' => DeploymentState::Requested,
                ])->save();

                /** @var list<int> $delays */
                $delays = array_values((array) config('game-ops.acquire_retry_delays', [30, 120]));
                $delay = (int) ($delays[$session->allocation_failures - 1] ?? end($delays));

                RequestLease::dispatch($next->id)->delay($delay)->afterCommit();

                return;
            }

            app(FailSession::class)->handle($session, FailureReason::ProvisioningFailed, $detail);
        });
    }
}
