<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

/**
 * Reads the chat out of what a CS2 server posts to an HTTP log address
 * (D-GOP-27, #760). The body is the server's whole log, one entry per line:
 *
 *     L 11/09/2026 - 10:00:00: "Name<2><[U:1:12345]><CT>" say "gg"
 *
 * Only `say` and `say_team` by a real player are chat; every other line
 * (kills, rounds, connects, cvar changes, RCON, the server's own `say`) is
 * ignored without being looked at any further. The SteamID in the third
 * field is used for one thing only, to tell a player from the console or a
 * bot, and is never returned: a parsed line holds the in-game name, the text
 * and whether it was team chat. Konventix's own replies come back as the
 * console's `say` (`Console<0><Console><Console>`), which is how the loop is
 * closed.
 *
 * The name is everything up to the first `<id><steam><team>"` group, so a
 * name with quotes or angle brackets is kept whole and a text that imitates
 * the group cannot forge another speaker. The log's timestamp has no time
 * zone, so it is not read as a time: it is only part of the line's identity
 * (`id`), and Konventix stamps a line with the moment it arrives.
 */
final class Cs2ChatLog
{
    private const string LINE = '/^L \d{2}\/\d{2}\/\d{4} - \d{2}:\d{2}:\d{2}(?:\.\d+)?: "(?<name>.*?)<\d+><(?<steam>[^<>]*)><[^<>]*>" (?<command>say|say_team) "(?<text>.*)"$/su';

    private const string PLAYER = '/^(?:\[U:\d+:\d+\]|STEAM_\d:\d:\d+|\d{17})$/';

    /**
     * @return list<array{id: string, player: string, text: string, team: bool}>
     */
    public static function parse(string $body): array
    {
        $lines = [];

        foreach (preg_split('/\r\n|\n|\r/', $body) ?: [] as $raw) {
            // Cheap test first: nearly every line of a log is not chat.
            if (! str_contains($raw, ' say')) {
                continue;
            }

            if (preg_match(self::LINE, $raw, $match) !== 1 || preg_match(self::PLAYER, $match['steam']) !== 1) {
                continue;
            }

            $team = $match['command'] === 'say_team';

            $lines[] = [
                'id' => substr(hash('sha256', $raw), 0, 32),
                'player' => $match['name'],
                'text' => $match['text'],
                'team' => $team,
            ];
        }

        return $lines;
    }
}
