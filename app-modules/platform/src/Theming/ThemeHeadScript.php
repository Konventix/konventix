<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Illuminate\Contracts\Support\Arrayable;

/**
 * The root template's theme loader (ADR-0074, D-THM-08): the stylesheet the
 * page starts with, the selection as tag-safe JSON, and
 * `resources/js/lib/themePicker.js` as a classic inline script that watches
 * that link for a load error and follows later changes. The JavaScript file is the single source — Vitest tests it, the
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
     * The stylesheet the root template links (final review I2): the PHP
     * mirror of `pickThemeStylesheet()` in themePicker.js — the stored
     * choice when an option with a file still offers it and it was made in
     * the selection's generation, the default's file otherwise, null when
     * neither has one. Rendered as a parser-created link, so it blocks the
     * first paint in every browser; both sides read the cases of
     * resources/js/lib/__fixtures__/themePicks.json.
     *
     * @param  array<string, mixed>  $selection
     */
    public static function pickedStylesheetUrl(array $selection): ?string
    {
        $urls = [];

        foreach (is_array($selection['options'] ?? null) ? $selection['options'] : [] as $option) {
            if (is_array($option) && is_string($option['id'] ?? null) && is_string($option['url'] ?? null) && $option['url'] !== '') {
                $urls[$option['id']] = $option['url'];
            }
        }

        $choice = $selection['choice'] ?? null;

        if (is_array($choice)
            && is_string($choice['themeId'] ?? null)
            && ($choice['generation'] ?? null) === ($selection['generation'] ?? null)
            && isset($urls[$choice['themeId']])) {
            return $urls[$choice['themeId']];
        }

        $defaultId = $selection['defaultThemeId'] ?? null;

        return is_string($defaultId) ? ($urls[$defaultId] ?? null) : null;
    }
}
