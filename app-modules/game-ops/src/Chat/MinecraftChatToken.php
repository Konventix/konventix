<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

/**
 * The Minecraft chat plugin's bearer credential (D-GOP-21, #760): 40 random
 * bytes, base64url, behind a `kvxmc_` prefix so a leaked one is recognisable.
 * Generated in the console and shown once; only the SHA-256 is stored
 * (`static_servers.chat_token_hash`), compared in constant time. The server's
 * ULID in the URL authenticates nothing.
 */
final class MinecraftChatToken
{
    public const string PREFIX = 'kvxmc_';

    /**
     * @return array{0: string, 1: string} the token, then its hash
     */
    public static function issue(): array
    {
        $token = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');

        return [$token, self::hash($token)];
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function matches(string $token, ?string $hash): bool
    {
        return $hash !== null && $token !== '' && hash_equals($hash, self::hash($token));
    }
}
