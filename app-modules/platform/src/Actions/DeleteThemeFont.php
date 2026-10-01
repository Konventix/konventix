<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * Removes a font from the list (D-THM-03) — refused while any theme names
 * its family (spec §4). The file goes after the row's deletion commits.
 *
 * Capability: platform.manage-theme-catalogue (checked at the controller).
 */
final class DeleteThemeFont
{
    public function __construct(
        private readonly DiskResolver $disks,
        private readonly ThemeUsage $usage,
    ) {}

    public function handle(ThemeFont $font): void
    {
        if ($this->usage->isFamilyInUse($font->family)) {
            throw ValidationException::withMessages([
                'font' => __('A theme still uses the font family :family. Choose another font in that theme first.', ['family' => $font->family]),
            ]);
        }

        $disk = $font->disk;
        $path = $font->path;

        DB::transaction(function () use ($font, $disk, $path): void {
            $font->delete();

            DB::afterCommit(fn () => rescue(fn () => $this->disks->filesystem($disk)->delete($path), report: false));
        });
    }
}
