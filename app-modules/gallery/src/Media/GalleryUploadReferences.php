<?php

declare(strict_types=1);

namespace Konventix\Gallery\Media;

use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\UploadReferences;

/**
 * Tells Platform's unattached-upload sweep (#426) that a gallery image
 * still carries its media item. Every gallery image also holds a `gallery`
 * `MediaUsage` row, which already spares it; this is the second safeguard
 * for a row whose usage went missing, because a deleted photo cannot come
 * back. Not gated by the module switch: a reference is a reference.
 */
final class GalleryUploadReferences implements UploadReferences
{
    public function isReferenced(string $mediaId, string $brandId): bool
    {
        return GalleryImage::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('media_item_id', $mediaId)
            ->exists();
    }
}
