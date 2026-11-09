<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status\Probes;

/**
 * Makes text a server sent safe to store and show: valid UTF-8, no control
 * characters, no Minecraft formatting codes, bounded length. The console and
 * the player page escape it again; this keeps the cache and the samples clean.
 */
final class Text
{
    public const int MAX = 120;

    public static function clean(string $value, int $max = self::MAX): ?string
    {
        $value = mb_scrub($value, 'UTF-8');
        $value = (string) preg_replace('/§./u', '', $value);
        $value = (string) preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
