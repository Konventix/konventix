<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

/**
 * A blank optional text is none: a block's heading or headline typed as
 * spaces falls back to the component's default instead of drawing an empty
 * line.
 */
final class BlankText
{
    public static function nullIfBlank(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : $text;
    }
}
