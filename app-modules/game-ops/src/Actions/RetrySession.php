<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The desk's "Retry" on a failed session (spec §4.4, §6.6): a TMT2 match left
 * from before is stopped, and the match is tried again. A lease it still holds
 * goes back and a fresh provisioning cycle starts with the next attempt's key
 * (the mode's provisioning decides where the next server comes from). A
 * server GameOps holds as a row, one the desk attached or one claimed from the
 * catalogue, is **kept**: it is a working server the desk chose or the pool
 * gave, so the match is configured on it again instead of giving it back and
 * asking Spawnpoint for another (A5, #783; the SX31 risk of review §4.1).
 * Only from `failed`. Audited as `game-ops.session-retried` (#751); `$record`
 * is false for `ConfigureAnyway`, which audits itself.
 */
final class RetrySession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, bool $record = true): Deployment
    {
        return DB::transaction(function () use ($session, $record): Deployment {
            $session = $this->lockSession($session);

            if ($session->state !== MatchSessionState::Failed) {
                throw IllegalSessionTransition::between($session->state, MatchSessionState::Provisioning);
            }

            $current = $session->currentDeployment();
            // A server held as a row stays; anything else goes back.
            $kept = $current !== null && ! $current->provider->holdsLeases() && $current->state->holdsServer() ? $current : null;

            if ($current !== null && $kept === null) {
                app(ReleaseDeployment::class)->handle($current);
            }

            if ($session->handler_match_id !== null) {
                AbortHandlerMatch::dispatch($session->id, $session->handler_match_id)->afterCommit();
            }

            $session->forceFill([
                'attempt' => $session->attempt + 1,
                'handler_match_id' => null,
                'webhook_token_hash' => null,
                'handler_misses' => 0,
            ])->save();

            $deployment = $kept !== null
                ? $this->reconfigure($session, $kept)
                : app(AcquireServer::class)->handle($session, false);

            if ($record) {
                AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-retried', (string) $session->getKey(), (string) $session->brand_id, ['attempt' => (int) $session->attempt]));
            }

            return $deployment;
        });
    }

    /**
     * The match configured again on the server the session still holds, the
     * way `AttachManualServer` sends a session on to configuring: the
     * deployment is ready again and the failure is cleared. The server's
     * secrets stay on its row.
     */
    private function reconfigure(MatchSession $session, Deployment $deployment): Deployment
    {
        $deployment->forceFill(['state' => DeploymentState::Ready])->save();

        SessionTransitions::move($session, MatchSessionState::Configuring);
        $session->forceFill([
            'failure_reason' => null,
            'failure_detail' => null,
            'failed_at' => null,
        ])->save();

        ConfigureMatch::dispatch($session->id)->afterCommit();

        return $deployment;
    }
}
