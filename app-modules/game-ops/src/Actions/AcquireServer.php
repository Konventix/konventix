<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ServerProviders;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Starts a provisioning cycle (spec §6.2): the lead tick at
 * `scheduled_at − lead_minutes`, or the desk's "Start server now". A
 * session that already holds or awaits a server answers that deployment, so
 * the tick and a click in the same minute ask Spawnpoint once (Review Focus
 * 1). From `waiting` or `failed` only. The mode's provisioning picks the
 * provider (A5, #783): a Spawnpoint lease goes out after commit, from
 * `RequestLease`, never inside this transaction; a catalogue server is
 * claimed in this transaction (`ServerPoolBusy` and nothing changed when none
 * is free), and the session is on its way to configuring at once.
 *
 * A request that asks for a server is audited (`game-ops.session-server-requested`,
 * #751): the tick's system actor, the desk, or a token. `$record` is false for
 * `RetrySession`, which audits the retry as a whole.
 *
 * Not in the plan: the attempt number moves past every attempt that already
 * has a deployment, so the idempotency key of a start from `failed` is new.
 */
final class AcquireServer implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public function __construct(private readonly ServerProviders $providers) {}

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, bool $record = true): Deployment
    {
        return DB::transaction(function () use ($session, $record): Deployment {
            $session = $this->lockSession($session);
            $current = $session->currentDeployment();

            if ($current !== null) {
                return $current;
            }

            // The mode says where the server comes from (A5, #783, D-GOP-32).
            $mode = GameMode::withoutBrandScope()->findOrFail($session->game_mode_id);
            $origin = $mode->provisioning->deploymentProvider()
                ?? throw ValidationException::withMessages(['server' => __('This mode has no server provisioning. Its matches are played by hand.')]);

            SessionTransitions::move($session, MatchSessionState::Provisioning);

            // A key is never reused: Spawnpoint would replay the lease of the
            // attempt that already ended. A desk start from `failed` therefore
            // moves on to the next attempt number.
            $lastAttempt = (int) Deployment::withoutBrandScope()->where('match_session_id', $session->id)->max('attempt');

            $session->forceFill([
                'attempt' => max($session->attempt, $lastAttempt + 1),
                'allocation_failures' => 0,
                'failure_reason' => null,
                'failure_detail' => null,
                'failed_at' => null,
            ])->save();

            $deployment = new Deployment;
            $deployment->forceFill([
                'brand_id' => $session->brand_id,
                'match_session_id' => $session->id,
                'provider' => $origin,
                'attempt' => $session->attempt,
                'state' => DeploymentState::Requested,
            ])->save();

            // A lease is requested after commit; a catalogue server is claimed
            // here, and a pool with none free rolls the whole start back.
            $this->providers->for($origin, (string) $session->brand_id)->request($session, $deployment);

            if ($record) {
                AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-server-requested', (string) $session->getKey(), (string) $session->brand_id, ['attempt' => (int) $session->attempt]));
            }

            return $deployment;
        });
    }
}
