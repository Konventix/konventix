<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Data\ThemeShapeData;
use Konventix\Platform\Models\ThemeFont;

/**
 * Everything a theme has to clear before it is stored and compiled
 * (ADR-0008, ADR-0074, D-THM-05), for every way in: the brand editor, an
 * import file, a catalogue theme. Refuses, never warns — ADR-0008's own
 * wording.
 *
 * Colours: known token names, values that parse as colours, and each
 * ADR-0055 pair's minimum (4.5:1 text, 3:1 control boundaries) for every pair
 * the save touches — light against the light defaults, dark on the effective
 * map the browser paints (dark defaults, light tokens, dark tokens) (moved unchanged from
 * UpdateBrandTheme). Shape: ShapeCatalog's ranges and lists. Fonts: a
 * family that is on the font list and safe to write into a stylesheet.
 */
final class ThemeDocumentValidator
{
    public function validate(ThemeDocumentData $document): void
    {
        $this->guardKnownTokenNames($document->tokens, 'tokens');
        $this->guardColorValues($document->tokens, 'tokens');
        $this->guardContrast($document->tokens, TokenCatalog::lightDefaults(), 'tokens', 'light', array_keys($document->tokens));

        $this->guardKnownTokenNames($document->darkTokens, 'darkTokens');
        $this->guardColorValues($document->darkTokens, 'darkTokens');
        // #389: the compiled file applies the light tokens in dark mode too
        // (`html:root` beats `.dark`), so dark is judged on that effective map.
        $this->guardContrast(
            array_merge($document->tokens, $document->darkTokens),
            TokenCatalog::darkDefaults(),
            'darkTokens',
            'dark',
            array_keys(array_merge($document->tokens, $document->darkTokens)),
        );

        $this->guardShape($document->shape);
        $this->guardFonts($document->fonts);
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function guardKnownTokenNames(array $tokens, string $field): void
    {
        $unknown = array_diff(array_keys($tokens), TokenCatalog::names());

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                $field => __('Unknown token name(s): :names.', ['names' => implode(', ', $unknown)]),
            ]);
        }
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function guardColorValues(array $tokens, string $field): void
    {
        foreach ($tokens as $name => $value) {
            if (! ContrastRatio::isColor($value)) {
                throw ValidationException::withMessages([
                    "{$field}.{$name}" => __("The value for ':name' is not a recognized CSS color (hex, rgb(), or hsl()).", ['name' => $name]),
                ]);
            }
        }
    }

    /**
     * Merges the submitted overrides onto the catalog's defaults for that
     * colour scheme, then checks each ADR-0008 pair the save actually
     * touches against the merged, effective value. Pairs the save does not
     * touch are skipped; the platform's own palette is held to account by
     * BrandDarkThemeTest's "ships platform defaults that pass BFSG".
     *
     * @param  array<string, string>  $tokens
     * @param  array<string, string>  $defaults
     * @param  list<string>  $touched
     */
    private function guardContrast(array $tokens, array $defaults, string $field, string $scheme, array $touched): void
    {
        $effective = array_merge($defaults, $tokens);

        foreach (TokenCatalog::contrastPairs() as $pair) {
            if (! in_array($pair['text'], $touched, true) && ! in_array($pair['surface'], $touched, true)) {
                continue;
            }

            $ratio = ContrastRatio::ratio($effective[$pair['text']], $effective[$pair['surface']]);

            if ($ratio < $pair['minimum']) {
                throw ValidationException::withMessages([
                    $field => __(
                        $scheme === 'dark'
                            ? "In dark mode, ':text' on ':surface' has a contrast ratio of :ratio:1, below the :minimum:1 BFSG minimum (ADR-0008)."
                            : "In light mode, ':text' on ':surface' has a contrast ratio of :ratio:1, below the :minimum:1 BFSG minimum (ADR-0008).",
                        [
                            'text' => $pair['text'],
                            'surface' => $pair['surface'],
                            'ratio' => sprintf('%.2f', $ratio),
                            'minimum' => sprintf('%.1f', $pair['minimum']),
                        ],
                    ),
                ]);
            }
        }
    }

    /**
     * Every refusal in one go, keyed by the field the editor shows it under.
     */
    private function guardShape(ThemeShapeData $shape): void
    {
        $errors = [];

        foreach (ShapeCatalog::GROUPS as $group) {
            $value = $shape->group($group);

            if ($value->radius < 0 || $value->radius > ShapeCatalog::MAX_RADIUS) {
                $errors["shape.{$group}.radius"] = __('The corner radius must be a whole number of pixels from 0 to :max.', ['max' => ShapeCatalog::MAX_RADIUS]);
            }

            if ($value->borderWidth < 0 || $value->borderWidth > ShapeCatalog::MAX_BORDER_WIDTH) {
                $errors["shape.{$group}.borderWidth"] = __('The border width must be a whole number of pixels from 0 to :max.', ['max' => ShapeCatalog::MAX_BORDER_WIDTH]);
            }

            if (! in_array($value->borderStyle, ShapeCatalog::BORDER_STYLES, true)) {
                $errors["shape.{$group}.borderStyle"] = __('The border style must be one of: :styles.', ['styles' => implode(', ', ShapeCatalog::BORDER_STYLES)]);
            }

            if (! in_array($value->shadow, ShapeCatalog::SHADOWS, true)) {
                $errors["shape.{$group}.shadow"] = __('The shadow must be one of: :shadows.', ['shadows' => implode(', ', ShapeCatalog::SHADOWS)]);
            }

            if (abs($value->shadowX) > ShapeCatalog::MAX_SHADOW_OFFSET) {
                $errors["shape.{$group}.shadowX"] = __('A hard shadow moves at most :max pixels in each direction.', ['max' => ShapeCatalog::MAX_SHADOW_OFFSET]);
            }

            if (abs($value->shadowY) > ShapeCatalog::MAX_SHADOW_OFFSET) {
                $errors["shape.{$group}.shadowY"] = __('A hard shadow moves at most :max pixels in each direction.', ['max' => ShapeCatalog::MAX_SHADOW_OFFSET]);
            }

            if (! in_array($value->shadowColor, TokenCatalog::names(), true)) {
                $errors["shape.{$group}.shadowColor"] = __("The shadow colour ':name' is not a colour token of the theme.", ['name' => $value->shadowColor]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function guardFonts(ThemeFontsData $fonts): void
    {
        $errors = [];

        foreach (['heading' => $fonts->heading, 'body' => $fonts->body] as $slot => $family) {
            if ($family === null) {
                continue;
            }

            if (! ThemeStylesheet::isFamily($family) || ! ThemeFont::query()->where('family', $family)->exists()) {
                $errors["fonts.{$slot}"] = __('There is no font :family on the font list.', ['family' => $family]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
