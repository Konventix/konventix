<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Chat\MinecraftWebhookUrl;
use Konventix\GameOps\Models\StaticServer;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The server a chat view belongs to (#760): the webhook URL ops put in the
 * plugin's config, whether a token exists (never the token) and when the
 * last line came in, and whether the desk can answer (RCON port and password
 * set, server enabled).
 */
#[TypeScript]
final class MinecraftChatServerData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandName,
        public readonly string $webhookUrl,
        public readonly bool $tokenSet,
        public readonly ?string $tokenRotatedAt,
        public readonly ?string $lastLineAt,
        public readonly bool $canReply,
        public readonly bool $isEnabled,
        public readonly ?string $competitionId,
    ) {}

    public static function ofModel(StaticServer $server, string $brandName): self
    {
        return new self(
            id: (string) $server->getKey(),
            name: $server->name,
            brandName: $brandName,
            webhookUrl: MinecraftWebhookUrl::for((string) $server->getKey()),
            tokenSet: $server->chat_token_hash !== null,
            tokenRotatedAt: $server->chat_token_rotated_at?->toIso8601String(),
            lastLineAt: $server->chat_last_line_at?->toIso8601String(),
            canReply: $server->is_enabled && $server->rcon_port !== null && $server->has_rcon_password,
            isEnabled: $server->is_enabled,
            competitionId: $server->competition_id,
        );
    }
}
