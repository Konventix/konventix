<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Data\ManualServerInput;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The desk runs the match on a hand-run server (D-GOP-05, spec §6.3): any
 * Spawnpoint deployment of the session goes back, the manual server becomes
 * the current deployment (ready, its passwords encrypted on the row), and
 * TMT2 is configured on it. Not on a live or finished session: a live match
 * that lost its server is `failed` first (lease expired, handler lost).
 */
final class AttachManualServer implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, ManualServerInput $input): Deployment
    {
        return DB::transaction(function () use ($session, $input): Deployment {
            $session = $this->lockSession($session);

            if ($session->state === MatchSessionState::Live || $session->state->isTerminal()) {
                throw IllegalSessionTransition::between($session->state, MatchSessionState::Configuring);
            }

            $current = $session->currentDeployment();

            if ($current !== null) {
                app(ReleaseDeployment::class)->handle($current);
            }

            $deployment = new Deployment;
            $deployment->forceFill([
                'brand_id' => $session->brand_id,
                'match_session_id' => $session->id,
                'provider' => DeploymentProvider::Manual,
                'attempt' => $session->attempt,
                'state' => DeploymentState::Ready,
                'host' => $input->host,
                'port' => $input->port,
                'tv_port' => null,
                'manual_secrets' => ['rcon_password' => $input->rconPassword, 'server_password' => $input->serverPassword],
            ])->save();

            if ($session->state !== MatchSessionState::Configuring) {
                SessionTransitions::move($session, MatchSessionState::Configuring);
            }

            // A TMT2 match left from a lost server is stopped, like a retry's:
            // the new server gets a new match and a new webhook token.
            if ($session->handler_match_id !== null) {
                AbortHandlerMatch::dispatch($session->id, $session->handler_match_id)->afterCommit();
            }

            $session->forceFill([
                'handler_match_id' => null,
                'webhook_token_hash' => null,
                'handler_misses' => 0,
                'failure_reason' => null,
                'failure_detail' => null,
                'failed_at' => null,
            ])->save();

            ConfigureMatch::dispatch($session->id)->afterCommit();

            return $deployment;
        });
    }
}
