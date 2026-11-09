<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

/**
 * The secret in a fun server's HTTP log address (D-GOP-27, #760): CS2 cannot
 * send a header, so the URL is the credential. 40 random bytes, base64url,
 * behind a `kvxcs2_` prefix so a leaked one is recognisable. The webhook
 * compares its SHA-256 in constant time (`MinecraftChatToken`'s rule, the
 * hash lives in the same column); Konventix itself keeps the secret
 * encrypted, because it registers the address on the server and must do so
 * again after every restart. It is never shown in the console.
 */
final class Cs2LogSecret
{
    public const string PREFIX = 'kvxcs2_';

    /** Where a secret may be in a URL: the route's constraint. */
    public const string PATTERN = '[A-Za-z0-9_-]{20,100}';

    /**
     * @return array{0: string, 1: string} the secret, then its hash
     */
    public static function issue(): array
    {
        $secret = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');

        return [$secret, MinecraftChatToken::hash($secret)];
    }

    /**
     * The address a server posts its log to. A string, not `route()`: the
     * console runs on the admin host and the server reaches the app on
     * `game-ops.cs2_chat.log_base_url` (the internal ingress inside the
     * cluster), else the app's public URL.
     */
    public static function url(string $serverId, string $secret): string
    {
        $base = (string) (config('game-ops.cs2_chat.log_base_url') ?: config('app.url'));

        return rtrim($base, '/').'/api/game-ops/webhooks/cs2-log/'.$serverId.'/'.$secret;
    }
}
