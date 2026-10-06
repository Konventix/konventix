<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * Who filed a `match_result_reports` row (spec A8): a side, or the game
 * server in `sides_confirm` / `desk_confirm`. A game-server report has no
 * entrant and no reporting person, at most one exists per match, and every
 * reader of the sides' claims ignores it (`MatchPowers::currentClaims()`
 * filters by entrant; the desk's dispute list by source).
 */
enum ReportSource: string
{
    case Participant = 'participant';
    case GameServer = 'game_server';
}
