<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Illuminate\Contracts\Support\Arrayable;

/**
 * The root template's theme loader (ADR-0074, D-THM-08): the selection as
 * tag-safe JSON, and `resources/js/lib/themePicker.js` as a classic inline
 * script. The JavaScript file is the single source — Vitest tests it, the
 * app bundle imports it, and this class inlines it with its `export`
 * keywords removed, wrapped in a function so nothing leaks onto `window`.
 */
final class ThemeHeadScript
{
    private const string SOURCE = 'js/lib/themePicker.js';

    /** Code, not request state: safe to keep across requests under Octane. */
    private static ?string $source = null;

    private function __construct() {}

    /**
     * The shared prop as an array, or null when there is nothing to load.
     *
     * @return array<string, mixed>|null
     */
    public static function selection(mixed $prop): ?array
    {
        if ($prop instanceof Arrayable) {
            $prop = $prop->toArray();
        }

        if (! is_array($prop) || ! is_array($prop['options'] ?? null) || $prop['options'] === []) {
            return null;
        }

        /** @var array<string, mixed> $prop */
        return $prop;
    }

    /**
     * Theme and brand names are tenant-controlled: `<`, `>`, `&` and quotes
     * are written as `\u003C`, `\u003E`… so nothing can close the script element.
     *
     * @param  array<string, mixed>  $selection
     */
    public static function json(array $selection): string
    {
        return json_encode($selection, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function source(): string
    {
        if (self::$source !== null) {
            return self::$source;
        }

        $module = (string) file_get_contents(resource_path(self::SOURCE));
        $script = (string) preg_replace('/^export\s+/m', '', $module);

        return self::$source = "(function () {\n".$script."\nbootThemeFromHead(document);\n})();";
    }

    /**
     * The default theme's file, for the `<noscript>` link.
     *
     * @param  array<string, mixed>  $selection
     */
    public static function defaultStylesheetUrl(array $selection): ?string
    {
        foreach ((array) ($selection['options'] ?? []) as $option) {
            if (is_array($option)
                && ($option['id'] ?? null) === ($selection['defaultThemeId'] ?? null)
                && is_string($option['url'] ?? null)) {
                return $option['url'];
            }
        }

        return null;
    }
}
