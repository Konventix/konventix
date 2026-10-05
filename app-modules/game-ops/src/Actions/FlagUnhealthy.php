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
use Konventix\GameOps\Events\SessionUnhealthy;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * No handler sign for too long (D-GOP-03): `SessionUnhealthy`, once, for the
 * desk's badge. Nothing is torn down.
 */
final class FlagUnhealthy implements AuthorizesRows, AuthorizingAction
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

            if ($session->state !== MatchSessionState::Live || $session->unhealthy_since !== null) {
                return;
            }

            $now = CarbonImmutable::now();
            $session->forceFill(['unhealthy_since' => $now])->save();

            AfterCommit::dispatch(new SessionUnhealthy(
                matchSessionId: $session->id,
                competitionMatchId: $session->competition_match_id,
                brandId: $session->brand_id,
                lastSeenAt: ($session->last_handler_seen_at ?? $session->live_at ?? $now)->toIso8601String(),
                detectedAt: $now->toIso8601String(),
            ));
        });
    }
}
