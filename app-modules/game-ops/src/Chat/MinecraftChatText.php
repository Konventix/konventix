<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

/**
 * The text rules of the Minecraft chat relay (#760, the plugin contract): at
 * most 256 characters of a line, 32 of a name, both through the CS2 chat's
 * allowlist (`ChatLineSanitizer`), so what is stored, shown in a room and
 * said back through RCON is already free of anything a command line or a
 * JSON text component could read as more than text.
 */
final class MinecraftChatText
{
    public const int MAX_TEXT = 256;

    public const int MAX_NAME = 32;

    /** The sanitised line, or null when nothing safe is left. */
    public static function line(string $text): ?string
    {
        return ChatLineSanitizer::forRcon($text, self::MAX_TEXT);
    }

    /** The sanitised in-game name, or a plain label when nothing safe is left. */
    public static function name(string $name): string
    {
        return ChatLineSanitizer::forRcon($name, self::MAX_NAME) ?? 'player';
    }

    /**
     * What is said in the game: `[Konventix] Name: text`, cut to 256, through
     * the sanitiser once more as a whole so a name cannot inject what a text
     * cannot.
     */
    public static function tellraw(string $name, string $text): ?string
    {
        return ChatLineSanitizer::forRcon('[Konventix] '.$name.': '.$text, self::MAX_TEXT);
    }

    /**
     * What is said in a CS2 server with `say` (D-GOP-27): `[Konventix] Name:
     * text`, through the sanitiser as a whole at CS2's own line length
     * (`game-ops.chat.max_line`). The quote and `;` that would end `say`'s
     * argument are not in the allowlist.
     */
    public static function say(string $name, string $text): ?string
    {
        return ChatLineSanitizer::forRcon('[Konventix] '.$name.': '.$text);
    }
}
