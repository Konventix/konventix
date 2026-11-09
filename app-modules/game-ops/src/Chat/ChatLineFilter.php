<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;

/**
 * Which game chat lines never reach the match room (spec A4.1, D-CHT-06):
 *
 * - **console** (`player === null`): the server or TMT2 talking — and every
 *   line Konventix relays comes back this way, so this is the loop guard;
 * - **team chat**: it would show one side's tactics to the other, and the
 *   operator chose no per-side channels;
 * - **empty** after trimming;
 * - **commands**: `.` is TMT2's prefix (`.ready`, `.pause`), `!` the common
 *   plugin prefix.
 *
 * Returns the `game_ops_chat_lines_total` outcome for a dropped line, null
 * for a line to keep — and null for every report that is not a chat line.
 * Applied in the webhook controller, before anything is queued: a dropped
 * line's text never reaches a job payload.
 */
final class ChatLineFilter
{
    public static function accept(HandlerReport $report): ?string
    {
        if ($report->kind !== HandlerReportKind::ChatLine || $report->chat === null) {
            return null;
        }

        if ($report->chat['steam_id64'] === '') {
            return 'dropped_console';
        }

        if ($report->chat['team_chat']) {
            return 'dropped_team';
        }

        return self::acceptText($report->chat['message']);
    }

    /**
     * The empty and command rules alone, for a source that has already
     * decided who said it and where (the Minecraft plugin, #760: it sends
     * public chat only, no console and no team chat).
     */
    public static function acceptText(string $text): ?string
    {
        $message = trim($text);

        if ($message === '') {
            return 'dropped_empty';
        }

        if (str_starts_with($message, '.') || str_starts_with($message, '!')) {
            return 'dropped_command';
        }

        return null;
    }
}
