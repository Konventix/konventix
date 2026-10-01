<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Theming\ThemeFontFace;
use Konventix\Platform\Theming\ThemeStylesheet;
use RuntimeException;

/**
 * Writes a theme's stylesheet (ADR-0074, D-THM-05) and records where it is.
 *
 * The file name is the content hash, so a browser may cache it for a year
 * (`immutable`): a change is a new name, never new bytes under an old one.
 * A brand theme goes to the brand's media disk under the brand's directory
 * (so `PurgeBrandMedia` takes it along), a catalogue theme to the operator
 * media disk under `themes/`.
 *
 * Opens no transaction: callers run it inside theirs, so a write failure
 * rolls their save back (spec §7). The previous file is removed only once
 * that transaction commits — a rollback must not leave the row pointing at
 * a deleted file.
 */
final class CompileThemeStylesheet
{
    public function __construct(private readonly DiskResolver $disks) {}

    public function handle(Theme $theme): Theme
    {
        $css = ThemeStylesheet::compile($theme->document, $this->facesFor($theme->document->fonts));
        $hash = substr(hash('sha256', $css), 0, 16);

        $disk = $theme->brand_id === null
            ? $this->disks->operatorMediaDiskName()
            : $this->disks->mediaDiskNameFor((string) $theme->brand_id);

        $path = sprintf(
            '%sthemes/%s/%s.css',
            $theme->brand_id === null ? '' : $theme->brand_id.'/',
            $theme->getKey(),
            $hash,
        );

        $filesystem = $this->disks->filesystem($disk);

        if ($theme->css_disk === $disk && $theme->css_path === $path && $filesystem->exists($path)) {
            return $theme;
        }

        if ($filesystem->put($path, $css) === false) {
            throw new RuntimeException("The stylesheet of theme [{$theme->getKey()}] could not be written to [{$disk}].");
        }

        $previousDisk = $theme->css_disk;
        $previousPath = $theme->css_path;

        $theme->forceFill(['css_disk' => $disk, 'css_path' => $path, 'css_hash' => $hash])->save();

        if ($previousDisk !== null && $previousPath !== null && [$previousDisk, $previousPath] !== [$disk, $path]) {
            DB::afterCommit(fn () => $this->deleteQuietly($previousDisk, $previousPath));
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

    private function deleteQuietly(string $disk, string $path): void
    {
        rescue(fn () => $this->disks->filesystem($disk)->delete($path), report: false);
    }
}
