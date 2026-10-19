<?php

declare(strict_types=1);

namespace Konventix\Identity\Settings;

use Konventix\Identity\Enums\ValueSource;

/**
 * "Configuration default, console override" in one place (#533, ADR-0082),
 * for the sign-in provider settings.
 *
 * A stored text value wins when it is not blank; otherwise the configured
 * value applies when it is not blank; otherwise there is none. A stored
 * switch wins when it is not null, the most specific layer first; otherwise
 * the configured default applies. Pure functions: callers read the rows and
 * the config, this decides.
 */
final class Overrides
{
    public static function text(?string $stored, mixed $configured): ?string
    {
        if (self::filled($stored)) {
            return trim((string) $stored);
        }

        return self::filled($configured) ? trim((string) $configured) : null;
    }

    public static function textSource(?string $stored, mixed $configured): ValueSource
    {
        if (self::filled($stored)) {
            return ValueSource::Database;
        }

        return self::filled($configured) ? ValueSource::Environment : ValueSource::None;
    }

    /**
     * @param  bool|null  ...$overrides  most specific first (brand, then operator)
     */
    public static function flag(bool $configured, ?bool ...$overrides): bool
    {
        foreach ($overrides as $override) {
            if ($override !== null) {
                return $override;
            }
        }

        return $configured;
    }

    public static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
