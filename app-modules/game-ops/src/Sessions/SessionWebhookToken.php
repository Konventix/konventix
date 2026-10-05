<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

/**
 * The TMT2 webhook's credential (spec §8.2, D-GOP-14). TMT2 cannot sign, but
 * it sends back headers we set when creating the match: 40 random bytes,
 * base64url, a new one per configure. Only the SHA-256 is stored, and the
 * comparison is constant-time. A ULID in the URL authenticates nothing (the
 * LanCore defect).
 */
final class SessionWebhookToken
{
    public const string HEADER = 'X-Konventix-Session-Token';

    /**
     * @return array{0: string, 1: string} the token, then its hash
     */
    public static function issue(): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');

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
