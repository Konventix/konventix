<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Caption and alt text, trimmed; empty means none. Length limits (300, 255)
 * are the controller's validation.
 */
final class UpdateGalleryImage implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(GalleryImage $image, ?string $caption, ?string $altText): GalleryImage
    {
        $image->forceFill([
            'caption' => self::clean($caption),
            'alt_text' => self::clean($altText),
        ])->save();

        return $image;
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
