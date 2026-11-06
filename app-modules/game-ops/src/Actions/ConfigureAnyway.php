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
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * "Configure anyway" (spec §6.3 step 2): the desk accepts that players
 * without a linked Steam account are left out of TMT2's team lists. Only for
 * a session that failed on exactly that. With its server still held, TMT2
 * is configured on it; without one, a fresh cycle starts. Audited as
 * `game-ops.session-configured-anyway` (#751).
 */
final class ConfigureAnyway implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session): void
    {
        DB::transaction(function () use ($session): void {
            $session = $this->lockSession($session);

            if ($session->state !== MatchSessionState::Failed || $session->failure_reason !== FailureReason::MissingGameAccounts) {
                throw IllegalSessionTransition::between($session->state, MatchSessionState::Configuring);
            }

            AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-configured-anyway', (string) $session->getKey(), (string) $session->brand_id));
            $session->allow_missing_accounts = true;
            $current = $session->currentDeployment();

            if ($current !== null && $current->state === DeploymentState::Ready) {
                SessionTransitions::move($session, MatchSessionState::Configuring);
                $session->forceFill(['failure_reason' => null, 'failure_detail' => null, 'failed_at' => null])->save();
                ConfigureMatch::dispatch($session->id)->afterCommit();

                return;
            }

            $session->save();
            app(RetrySession::class)->handle($session, false);
        });
    }
}
