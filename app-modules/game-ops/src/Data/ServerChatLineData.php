<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\ServerChatLine;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of a catalogue server's chat in the console view (#760, D-GOP-27).
 * A hidden line carries no text: it is blanked here, not in the browser.
 * `direction` is `in` (a player said it) or `out` (the desk did); `source` is
 * `server` or `match` (said in a match played on the server); `isTeam` marks
 * CS2 team chat.
 */
#[TypeScript]
final class ServerChatLineData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $direction,
        public readonly string $saidAt,
        public readonly string $playerName,
        public readonly ?string $text,
        public readonly bool $isHidden,
        public readonly string $source = ServerChatLine::SOURCE_SERVER,
        public readonly bool $isTeam = false,
    ) {}

    public static function ofModel(ServerChatLine $line): self
    {
        return new self(
            id: (string) $line->getKey(),
            direction: $line->direction,
            saidAt: $line->said_at->toIso8601String(),
            playerName: $line->player_name,
            text: $line->hidden_at === null ? $line->text : null,
            isHidden: $line->hidden_at !== null,
            source: $line->source,
            isTeam: $line->is_team,
        );
    }
}
