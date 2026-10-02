<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Konventix\Gallery\Models\GalleryImage;

/**
 * Caption and alt text, trimmed; empty means none. Length limits (300, 255)
 * are the controller's validation.
 */
final class UpdateGalleryImage
{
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
