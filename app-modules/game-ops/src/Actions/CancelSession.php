<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The match will not be played here (spec §6.5): `MatchCancelled`, or the
 * desk abandoning the session. Any state but terminal ends `cancelled`, the
 * current server goes back, and a TMT2 match is stopped after commit. A
 * terminal session stays as it is. Announces `MatchSessionClosed` after commit (#423).
 */
final class CancelSession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    /**
     * @param  string  $reason  a `MatchSessionClosed` reason: `cancelled` for a retraction or a finished match,
     *                          `abandoned` when the desk gave up (`AbandonSession`)
     */
    public function handle(MatchSession $session, string $reason = MatchSessionClosed::CANCELLED): void
    {
        DB::transaction(function () use ($session, $reason): void {
            $session = $this->lockSession($session);

            if ($session->state->isTerminal()) {
                return;
            }

            SessionTransitions::move($session, MatchSessionState::Cancelled);
            $session->forceFill(['ended_at' => CarbonImmutable::now(), 'unhealthy_since' => null])->save();

            $current = $session->currentDeployment();

            if ($current !== null) {
                app(ReleaseDeployment::class)->handle($current);
            }

            if ($session->handler_match_id !== null) {
                AbortHandlerMatch::dispatch($session->id, $session->handler_match_id)->afterCommit();
            }

            AfterCommit::dispatch(new MatchSessionClosed(
                matchSessionId: $session->id,
                competitionMatchId: $session->competition_match_id,
                brandId: $session->brand_id,
                reason: $reason,
                at: CarbonImmutable::now()->toIso8601String(),
            ));
        });
    }
}
