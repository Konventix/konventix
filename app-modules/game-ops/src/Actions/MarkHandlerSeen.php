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
use Konventix\GameOps\Events\SessionRecovered;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A handler sign (spec §6.5, §6.6): any TMT2 webhook or a successful probe.
 * Stamps the clock (never backwards), resets the miss count, and clears an
 * unhealthy flag with `SessionRecovered`. Only for a live session.
 */
final class MarkHandlerSeen implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, CarbonImmutable $at): void
    {
        DB::transaction(function () use ($session, $at): void {
            $session = $this->lockSession($session);

            if ($session->state !== MatchSessionState::Live) {
                return;
            }

            $wasUnhealthy = $session->unhealthy_since !== null;

            $session->forceFill([
                'last_handler_seen_at' => $session->last_handler_seen_at === null || $at->greaterThan($session->last_handler_seen_at) ? $at : $session->last_handler_seen_at,
                'handler_misses' => 0,
                'unhealthy_since' => null,
            ])->save();

            if ($wasUnhealthy) {
                AfterCommit::dispatch(new SessionRecovered(
                    matchSessionId: $session->id,
                    competitionMatchId: $session->competition_match_id,
                    brandId: $session->brand_id,
                    recoveredAt: $at->toIso8601String(),
                ));
            }
        });
    }
}
