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
use Konventix\Platform\Data\ThemeFontUploadData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\ThemeUsage;
use RuntimeException;

/**
 * Adds a WOFF2 file to the operator's font list (D-THM-03). The file is
 * checked by its signature, stored under its content hash on the operator
 * media disk (plan "Resolved" 1), and served only by Konventix. A family a
 * theme already names gains a face, so those themes' stylesheets are
 * compiled again in the same transaction.
 *
 * Capability: platform.manage-theme-catalogue (checked by the dispatcher).
 */
final class StoreThemeFont implements AuthorizesRows, AuthorizingAction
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

    /** The first four bytes of every WOFF2 file (W3C WOFF2, section 3). */
    private const string WOFF2_SIGNATURE = 'wOF2';

    public function __construct(
        private readonly DiskResolver $disks,
        private readonly CompileThemeStylesheet $compile,
        private readonly ThemeUsage $usage,
    ) {}

    public function handle(ThemeFontUploadData $data, ?string $uploadedByUserId): ThemeFont
    {
        $bytes = (string) $data->file->get();

        if (! str_starts_with($bytes, self::WOFF2_SIGNATURE)) {
            throw ValidationException::withMessages(['file' => __('The file is not a WOFF2 font.')]);
        }

        $hash = substr(hash('sha256', $bytes), 0, 16);
        $disk = $this->disks->operatorMediaDiskName();

        return DB::transaction(function () use ($data, $bytes, $hash, $disk, $uploadedByUserId): ThemeFont {
            $font = new ThemeFont([
                'display_name' => trim($data->displayName),
                'family' => trim($data->family),
                'weights' => self::weights($data->weights),
                'styles' => self::styles($data->styles),
            ]);
            $font->id = $font->newUniqueId();
            $path = "theme-fonts/{$font->id}/{$hash}.woff2";

            if ($this->disks->filesystem($disk)->put($path, $bytes) === false) {
                throw new RuntimeException("The font file could not be written to [{$disk}].");
            }

            $font->forceFill([
                'disk' => $disk,
                'path' => $path,
                'file_hash' => $hash,
                'size_bytes' => strlen($bytes),
                'uploaded_by_user_id' => $uploadedByUserId,
            ])->save();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.theme-font-uploaded', (string) $font->getKey(), null, ['family' => $font->family, 'size_bytes' => $font->size_bytes]));

            foreach ($this->usage->themesUsingFamily($font->family) as $theme) {
                $this->compile->handle($theme);
            }

            return $font;
        });
    }

    /**
     * @param  array<int, int|string>  $weights
     * @return list<int>
     */
    public static function weights(array $weights): array
    {
        $values = array_values(array_unique(array_map(intval(...), $weights)));
        sort($values);

        return $values;
    }

    /**
     * @param  array<int, string>  $styles
     * @return list<string>
     */
    public static function styles(array $styles): array
    {
        return array_values(array_intersect(['normal', 'italic'], array_map(strval(...), $styles)));
    }
}
