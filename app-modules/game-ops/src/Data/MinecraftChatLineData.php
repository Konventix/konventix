<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\MinecraftChatLine;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of a Minecraft server's chat in the console view (#760). A hidden
 * line carries no text: it is blanked here, not in the browser. `direction`
 * is `in` (a player said it) or `out` (the desk did).
 */
#[TypeScript]
final class MinecraftChatLineData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $direction,
        public readonly string $saidAt,
        public readonly string $playerName,
        public readonly ?string $text,
        public readonly bool $isHidden,
    ) {}

    public static function ofModel(MinecraftChatLine $line): self
    {
        return new self(
            id: (string) $line->getKey(),
            direction: $line->direction,
            saidAt: $line->said_at->toIso8601String(),
            playerName: $line->player_name,
            text: $line->hidden_at === null ? $line->text : null,
            isHidden: $line->hidden_at !== null,
        );
    }
}
