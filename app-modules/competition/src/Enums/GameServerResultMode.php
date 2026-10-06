<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * What happens to a result the game server reports (0.21.0 spec A8,
 * D-CHT-13; amends D-CMP-11). The discipline carries the default
 * (`disciplines.game_server_results`), a competition may override it
 * (`competitions.game_server_results`, null = follow the discipline).
 *
 * - `automatic`: recorded directly, as since 0.20.0;
 * - `sides_confirm`: filed as a game-server report both sides confirm;
 *   escalated to the desk after `game_server_confirm_minutes`;
 * - `desk_confirm`: filed straight into the desk's queue;
 * - `off`: written to the match timeline only, never a report.
 */
enum GameServerResultMode: string
{
    case Automatic = 'automatic';
    case SidesConfirm = 'sides_confirm';
    case DeskConfirm = 'desk_confirm';
    case Off = 'off';
}
