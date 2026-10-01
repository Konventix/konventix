<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Theming\ThemeFontFace;
use Konventix\Platform\Theming\ThemeStylesheet;

/**
 * Compiles a theme's stylesheet (ADR-0074, D-THM-05) and stores it on the
 * theme's own row (`css`) with its content hash (`css_hash`) — no file, no
 * disk. The application serves it from there through its cache
 * (`ThemeStylesheetController`).
 *
 * The URL carries the hash, so a browser may cache it for a year
 * (`immutable`): a change is a new hash, never new bytes under an old one.
 * Compiling is deterministic, so an unchanged theme writes nothing.
 *
 * Opens no transaction: callers run it inside theirs, so the stylesheet and
 * the document it was compiled from are saved together or not at all
 * (spec §7).
 */
final class CompileThemeStylesheet
{
    public function handle(Theme $theme): Theme
    {
        $css = ThemeStylesheet::compile($theme->document, $this->facesFor($theme->document->fonts));

        $theme->forceFill(['css' => $css, 'css_hash' => substr(hash('sha256', $css), 0, 16)]);

        if ($theme->isDirty(['css', 'css_hash'])) {
            $theme->save();
        }

        return $theme;
    }

    /**
     * Every file of every family the theme names.
     *
     * @return list<ThemeFontFace>
     */
    private function facesFor(ThemeFontsData $fonts): array
    {
        $families = array_values(array_filter([$fonts->heading, $fonts->body], static fn (?string $family): bool => $family !== null));

        if ($families === []) {
            return [];
        }

        return array_values(ThemeFont::query()
            ->whereIn('family', $families)
            ->orderBy('family')
            ->orderBy('id')
            ->get()
            ->map(static fn (ThemeFont $font): ThemeFontFace => $font->face())
            ->all());
    }
}
