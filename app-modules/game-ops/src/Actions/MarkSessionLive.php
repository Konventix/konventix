<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionMovedOn;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * TMT2 accepted the match (spec §6.3 step 4). Re-checked under lock: the
 * session must still be `configuring` and this deployment still its current,
 * ready server; otherwise `SessionMovedOn`, and the job aborts the TMT2 match
 * it just created (Review Focus 3).
 */
final class MarkSessionLive implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, Deployment $deployment, string $handlerMatchId, string $webhookTokenHash, ?string $serverPassword): void
    {
        DB::transaction(function () use ($deployment, $handlerMatchId, $webhookTokenHash, $serverPassword): void {
            [$session, $deployment] = $this->lockDeployment($deployment);

            $isCurrent = $session->currentDeployment()?->is($deployment) ?? false;

            if ($session->state !== MatchSessionState::Configuring || ! $isCurrent || $deployment->state !== DeploymentState::Ready) {
                throw new SessionMovedOn('The session moved on while its match was being configured.');
            }

            SessionTransitions::move($session, MatchSessionState::Live);

            $now = CarbonImmutable::now();
            $session->forceFill([
                'handler_match_id' => $handlerMatchId,
                'webhook_token_hash' => $webhookTokenHash,
                'live_at' => $now,
                'last_handler_seen_at' => $now,
                'handler_misses' => 0,
                'unhealthy_since' => null,
                'failure_reason' => null,
                'failure_detail' => null,
                'failed_at' => null,
            ])->save();

            $deployment->forceFill(['state' => DeploymentState::InUse])->save();

            AfterCommit::dispatch(new MatchSessionLive(
                matchSessionId: $session->id,
                competitionMatchId: $session->competition_match_id,
                brandId: $session->brand_id,
                deploymentId: $deployment->id,
                connectHost: (string) $deployment->host,
                connectPort: (int) $deployment->port,
                tvPort: $deployment->tv_port,
                serverPassword: $serverPassword,
                startedAt: $now->toIso8601String(),
            ));
        });
    }
}
