<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

/**
 * The URL ops enter in the chat plugin's config (#760): the app's public
 * URL plus the webhook route. A string, not `route()`, because the console
 * runs on the admin host and the plugin posts to the public one.
 */
final class MinecraftWebhookUrl
{
    public static function for(string $serverId): string
    {
        return rtrim((string) config('app.url'), '/').'/api/game-ops/webhooks/minecraft/'.$serverId;
    }
}
