<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A match was announced again without a game GameOps can run (C1, #784,
 * CONTRACT-02): no game or mode any more, a retired or unknown game, a mode
 * that is gone, or a game played by hand. Its open session would otherwise
 * keep leasing and start the match. It is abandoned like the desk would
 * (`CancelSession`: the server goes back, a TMT2 match is stopped), with the
 * reason as its detail for the session page, and audited as
 * `game-ops.session-retracted`. No open session: nothing to do.
 */
final class RetractMatchSession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public const string NO_GAME = 'The match no longer names a game and mode, so it is played by hand.';

    public const string GAME_UNUSABLE = 'The match\'s game is retired or unknown here, so it is played by hand.';

    public const string MODE_GONE = 'The match\'s game mode no longer exists, so it is played by hand.';

    public const string PLAYED_BY_HAND = 'The match\'s game is played by hand now, with no server.';

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(string $brandId, string $competitionMatchId, string $reason): ?MatchSession
    {
        return DB::transaction(function () use ($brandId, $competitionMatchId, $reason): ?MatchSession {
            $session = MatchSession::withoutBrandScope()
                ->forBrand($brandId)
                ->where('competition_match_id', $competitionMatchId)
                ->lockForUpdate()
                ->first();

            if ($session === null || $session->state->isTerminal()) {
                return null;
            }

            app(CancelSession::class)->handle($session, MatchSessionClosed::ABANDONED);

            $session->refresh()->forceFill(['failure_detail' => $reason])->save();

            AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-retracted', (string) $session->getKey(), $session->brand_id, [
                'competition_match_id' => $session->competition_match_id,
                'engine' => $session->engine->value,
                'reason' => $reason,
            ]));

            return $session;
        });
    }
}
