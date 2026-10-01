<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Data\ThemeShapeData;
use Konventix\Platform\Data\ThemeShapeGroupData;

/**
 * Turns a v3 theme document into the CSS file a browser loads (ADR-0074,
 * D-THM-05). A pure function: no I/O, the same input always yields the same
 * bytes, so the file name can be the content hash.
 *
 * The file declares only what differs from the platform defaults in
 * resources/css/app.css — colour overrides, changed shape fields, chosen
 * fonts. Selectors are `html:root` and `html:root.dark` rather than `:root`
 * and `.dark`: the higher specificity wins against app.css wherever Vite
 * happens to put its styles, and keeps today's cascade (a light override
 * beats app.css's `.dark` default, as the old inline block did).
 *
 * Validation is `ThemeDocumentValidator`'s job; this class still refuses to
 * write anything that could break out of a declaration, because the
 * document in the database is tenant-controlled and the file is served from
 * every brand host.
 */
final class ThemeStylesheet
{
    public const string LIGHT_SELECTOR = 'html:root';

    public const string DARK_SELECTOR = 'html:root.dark';

    /** The body stack app.css declares as `--body-font`; a theme font falls back to it (spec §7). */
    public const string DEFAULT_FONT_STACK = "'Instrument Sans', ui-sans-serif, system-ui, sans-serif, 'Apple Color Emoji', 'Segoe UI Emoji', 'Segoe UI Symbol', 'Noto Color Emoji'";

    /** Letters, digits, space, underscore, hyphen; starts with a letter or digit; at most 64. */
    public const string FAMILY_PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} _-]{0,63}\z/u';

    private const string SAFE_VALUE = '/^[#a-zA-Z0-9 ,.%()\/-]{1,64}\z/';

    private const string SAFE_URL = '/^\/[A-Za-z0-9\/._-]{1,240}\z/';

    private function __construct() {}

    /**
     * @param  list<ThemeFontFace>  $fontFaces
     */
    public static function compile(ThemeDocumentData $document, array $fontFaces): string
    {
        $lines = ['/* '.ThemeDocumentData::FORMAT.' */'];

        foreach (self::referencedFaces($document->fonts, $fontFaces) as $face) {
            array_push($lines, ...self::faceRules($face));
        }

        $light = [
            ...self::colourDeclarations($document->tokens),
            ...self::shapeDeclarations($document->shape),
            ...self::fontDeclarations($document->fonts),
        ];

        if ($light !== []) {
            $lines[] = self::LIGHT_SELECTOR.'{'.implode(';', $light).'}';
        }

        $dark = self::colourDeclarations($document->darkTokens);

        if ($dark !== []) {
            $lines[] = self::DARK_SELECTOR.'{'.implode(';', $dark).'}';
        }

        return implode("\n", $lines)."\n";
    }

    public static function isFamily(string $family): bool
    {
        return preg_match(self::FAMILY_PATTERN, $family) === 1;
    }

    /**
     * The custom properties one selector block of a compiled file declares,
     * keyed without the leading `--` — what tests and the backfill compare.
     *
     * @return array<string, string>
     */
    public static function declarationsIn(string $css, string $selector): array
    {
        if (preg_match('/^'.preg_quote($selector, '/').'\{([^}]*)\}$/m', $css, $match) !== 1) {
            return [];
        }

        $declarations = [];

        foreach (explode(';', $match[1]) as $declaration) {
            [$name, $value] = explode(':', $declaration, 2);
            $declarations[substr($name, 2)] = $value;
        }

        return $declarations;
    }

    /**
     * @param  array<string, string>  $tokens
     * @return list<string>
     */
    private static function colourDeclarations(array $tokens): array
    {
        $declarations = [];

        foreach (TokenCatalog::names() as $name) {
            $value = $tokens[$name] ?? null;

            if (is_string($value) && ContrastRatio::isColor($value) && preg_match(self::SAFE_VALUE, $value) === 1) {
                $declarations[] = "--{$name}:{$value}";
            }
        }

        return $declarations;
    }

    /**
     * @return list<string>
     */
    private static function shapeDeclarations(ThemeShapeData $shape): array
    {
        $declarations = [];

        foreach (ShapeCatalog::GROUPS as $group) {
            $value = $shape->group($group);
            $default = ShapeCatalog::defaults()[$group];

            if ($value->radius !== $default['radius']) {
                $declarations[] = "--{$group}-radius:".self::pixels($value->radius, 0, ShapeCatalog::MAX_RADIUS);
            }

            if ($value->borderWidth !== $default['borderWidth']) {
                $declarations[] = "--{$group}-border-width:".self::pixels($value->borderWidth, 0, ShapeCatalog::MAX_BORDER_WIDTH);
            }

            if ($value->borderStyle !== $default['borderStyle'] && in_array($value->borderStyle, ShapeCatalog::BORDER_STYLES, true)) {
                $declarations[] = "--{$group}-border-style:{$value->borderStyle}";
            }

            $shadow = self::shadowValue($value);

            if ($shadow !== null) {
                foreach (ShapeCatalog::shadowVariables($group) as $variable) {
                    $declarations[] = "--{$variable}:{$shadow}";
                }
            }

            array_push($declarations, ...self::flatDeclarations($group, $value, $default));
        }

        return $declarations;
    }

    /**
     * What reaches the elements that carry no border or shadow by default
     * (plan "Resolved" 22). app.css leaves these variables undeclared, and
     * undeclared they are exactly today's look, so they are declared only
     * where a theme departs from the defaults: a changed control border
     * (width or style, unless it is removed) lands on filled controls in
     * the border token's colour, a hard shadow on flat controls and
     * surfaces. "None" needs nothing — they are flat already — and "soft"
     * is the default.
     *
     * @param  array{radius: int, borderWidth: int, borderStyle: string, shadow: string, shadowX: int, shadowY: int, shadowColor: string}  $default
     * @return list<string>
     */
    private static function flatDeclarations(string $group, ThemeShapeGroupData $value, array $default): array
    {
        $declarations = [];

        $bordersChanged = $value->borderWidth !== $default['borderWidth'] || $value->borderStyle !== $default['borderStyle'];
        $bordersShown = $value->borderWidth > 0
            && $value->borderStyle !== 'none'
            && in_array($value->borderStyle, ShapeCatalog::BORDER_STYLES, true);

        if (in_array($group, ShapeCatalog::FLAT_BORDER_GROUPS, true) && $bordersChanged && $bordersShown) {
            $declarations[] = "--{$group}-flat-border-width:".self::pixels($value->borderWidth, 0, ShapeCatalog::MAX_BORDER_WIDTH);
            $declarations[] = "--{$group}-flat-border-color:var(--border)";
        }

        if (in_array($group, ShapeCatalog::FLAT_SHADOW_GROUPS, true) && $value->shadow === 'hard') {
            $shadow = self::shadowValue($value);

            if ($shadow !== null) {
                $declarations[] = "--{$group}-flat-shadow:{$shadow}";
            }
        }

        return $declarations;
    }

    /**
     * Null for "soft": soft is the platform default, so nothing is declared
     * and app.css's own value stays in force. "none" is Tailwind's
     * transparent shadow — a bare `none` inside the composed box-shadow list
     * would invalidate the focus ring as well.
     */
    private static function shadowValue(ThemeShapeGroupData $group): ?string
    {
        return match (true) {
            $group->shadow === 'none' => '0 0 #0000',
            $group->shadow === 'hard' && in_array($group->shadowColor, TokenCatalog::names(), true) => sprintf(
                '%s %s 0 0 var(--%s)',
                self::pixels($group->shadowX, -ShapeCatalog::MAX_SHADOW_OFFSET, ShapeCatalog::MAX_SHADOW_OFFSET),
                self::pixels($group->shadowY, -ShapeCatalog::MAX_SHADOW_OFFSET, ShapeCatalog::MAX_SHADOW_OFFSET),
                $group->shadowColor,
            ),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private static function fontDeclarations(ThemeFontsData $fonts): array
    {
        $declarations = [];

        if ($fonts->body !== null && self::isFamily($fonts->body)) {
            $declarations[] = sprintf('--body-font:"%s", %s', $fonts->body, self::DEFAULT_FONT_STACK);
        }

        if ($fonts->heading !== null && self::isFamily($fonts->heading)) {
            $declarations[] = sprintf('--heading-font:"%s", var(--body-font)', $fonts->heading);
        }

        return $declarations;
    }

    /**
     * @param  list<ThemeFontFace>  $faces
     * @return list<ThemeFontFace>
     */
    private static function referencedFaces(ThemeFontsData $fonts, array $faces): array
    {
        $families = array_values(array_filter(
            [$fonts->heading, $fonts->body],
            static fn (?string $family): bool => $family !== null && self::isFamily($family),
        ));

        $referenced = array_values(array_filter(
            $faces,
            static fn (ThemeFontFace $face): bool => in_array($face->family, $families, true),
        ));

        usort($referenced, static fn (ThemeFontFace $a, ThemeFontFace $b): int => [$a->family, $a->url] <=> [$b->family, $b->url]);

        return $referenced;
    }

    /**
     * @return list<string>
     */
    private static function faceRules(ThemeFontFace $face): array
    {
        if (! self::isFamily($face->family) || preg_match(self::SAFE_URL, $face->url) !== 1) {
            return [];
        }

        $weights = array_values(array_filter(
            array_map(intval(...), $face->weights),
            static fn (int $weight): bool => $weight >= 100 && $weight <= 900,
        ));

        if ($weights === []) {
            return [];
        }

        $weight = min($weights) === max($weights) ? (string) min($weights) : min($weights).' '.max($weights);
        $rules = [];

        foreach (array_values(array_intersect(['normal', 'italic'], $face->styles)) as $style) {
            $rules[] = sprintf(
                '@font-face{font-family:"%s";font-style:%s;font-weight:%s;font-display:swap;src:url("%s") format("woff2")}',
                $face->family,
                $style,
                $weight,
                $face->url,
            );
        }

        return $rules;
    }

    private static function pixels(int $value, int $minimum, int $maximum): string
    {
        return max($minimum, min($maximum, $value)).'px';
    }
}
