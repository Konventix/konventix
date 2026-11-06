<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * Removes a font from the list (D-THM-03) — refused while any theme names
 * its family (spec §4). The file goes after the row's deletion commits.
 *
 * Capability: platform.manage-theme-catalogue (checked by the dispatcher).
 */
final class DeleteThemeFont implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageThemeCatalogue;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActAsOperator($actor);
    }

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

            AfterCommit::dispatch(new PlatformActionRecorded('platform.theme-font-deleted', (string) $font->getKey(), null, ['family' => $font->family]));

            DB::afterCommit(fn () => rescue(fn () => $this->disks->filesystem($disk)->delete($path), report: false));
        });
    }
}
