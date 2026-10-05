<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The desk's "Retry" on a failed session (spec §4.4, §6.6): whatever server
 * it still holds goes back, a TMT2 match left from before is stopped, and a
 * fresh provisioning cycle starts with the next attempt's key. Only from
 * `failed`.
 */
final class RetrySession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session): Deployment
    {
        return DB::transaction(function () use ($session): Deployment {
            $session = $this->lockSession($session);

            if ($session->state !== MatchSessionState::Failed) {
                throw IllegalSessionTransition::between($session->state, MatchSessionState::Provisioning);
            }

            $current = $session->currentDeployment();

            if ($current !== null) {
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

            return app(AcquireServer::class)->handle($session);
        });
    }
}
