<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Typed access for `users.preferences` (ADR-0009: a JSON column is acceptable
 * only behind a typed cast — never a free-form array). Cast onto the `User`
 * model via `AccountPreferencesData::class.':default'`, so `$user->preferences`
 * is always this object, never a raw array or null.
 *
 * Deliberately small. Add typed properties here as modules grow preference
 * needs — never widen `preferences` back into an untyped blob.
 *
 * The stored JSON outlives the class: an account saved before a field existed
 * has no value for it and reads as the default, a key a later release dropped
 * is ignored, and a value of the wrong type falls back to the default instead
 * of failing the whole load of the user (`prepareForPipeline`).
 */
#[TypeScript]
final class AccountPreferencesData extends Data
{
    public function __construct(
        public readonly bool $emailNotifications = true,
        /**
         * D-SRC-13, #677: the operator console's plain-key shortcuts ("g e",
         * "/", "?"). On by default and for every account that has no stored
         * value; `Ctrl/Cmd+K` is not governed by it (WCAG 2.1.4 asks only that
         * single-character keys can be switched off).
         */
        public readonly bool $consoleShortcuts = true,
    ) {}

    /**
     * Keeps only the fields this class knows, as booleans. `filter_var`
     * reads `"0"`, `"false"` and `0` as off and anything it cannot read as
     * the default.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<string, bool>
     */
    public static function prepareForPipeline(array $properties): array
    {
        $clean = [];

        foreach (['emailNotifications', 'consoleShortcuts'] as $name) {
            $raw = $properties[$name] ?? null;
            $value = is_bool($raw) || is_int($raw) || is_string($raw)
                ? filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                : null;

            if ($value !== null) {
                $clean[$name] = $value;
            }
        }

        return $clean;
    }
}
