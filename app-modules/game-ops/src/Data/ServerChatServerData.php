<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Chat\MinecraftWebhookUrl;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The server a chat view belongs to (#760, D-GOP-27), Minecraft or CS2. For
 * Minecraft: the webhook URL ops put in the plugin's config (`webhookUrl`),
 * whether a token exists (never the token) and when it was rotated. For CS2:
 * no URL and no token are shown (the log address's secret is Konventix's
 * alone), only whether the "fun server" switch is on (`isFunServer`), when the
 * log address was last seen on the server (`logRegisteredAt`) and when the
 * secret was last replaced (`tokenRotatedAt`). Both: when the last line came
 * in, and whether the desk can answer (RCON password set, server enabled, an
 * RCON port for Minecraft).
 */
#[TypeScript]
final class ServerChatServerData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandName,
        public readonly ServerKind $kind,
        public readonly ?string $webhookUrl,
        public readonly bool $tokenSet,
        public readonly ?string $tokenRotatedAt,
        public readonly ?string $lastLineAt,
        public readonly bool $canReply,
        public readonly bool $isEnabled,
        public readonly ?string $competitionId,
        public readonly bool $isFunServer = false,
        public readonly ?string $logRegisteredAt = null,
    ) {}

    public static function ofModel(StaticServer $server, string $brandName): self
    {
        $minecraft = $server->kind === ServerKind::MinecraftJava;

        return new self(
            id: (string) $server->getKey(),
            name: $server->name,
            brandName: $brandName,
            kind: $server->kind,
            webhookUrl: $minecraft ? MinecraftWebhookUrl::for((string) $server->getKey()) : null,
            tokenSet: $server->chat_token_hash !== null,
            tokenRotatedAt: $server->chat_token_rotated_at?->toIso8601String(),
            lastLineAt: $server->chat_last_line_at?->toIso8601String(),
            canReply: $server->is_enabled && $server->has_rcon_password && ($server->rcon_port !== null || ! $minecraft),
            isEnabled: $server->is_enabled,
            competitionId: $server->competition_id,
            isFunServer: $server->is_fun_server,
            logRegisteredAt: $server->chat_log_registered_at?->toIso8601String(),
        );
    }
}
