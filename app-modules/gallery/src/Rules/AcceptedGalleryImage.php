<?php

declare(strict_types=1);

namespace Konventix\Gallery\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Konventix\Platform\Media\ImageRenderer;

/**
 * What a gallery upload must be (D-GAL-04): JPEG, PNG or WebP by its bytes,
 * at most `ImageRenderer::MAX_PIXELS` — a 30 MB file can hold a panorama
 * that GD would need well over the worker's 512M to decode (Review Focus 4).
 * HEIC is recognised by name, type or the `ftyp` brand in its first bytes
 * and refused in words: the image ships GD only, which cannot read it
 * (ADR-0077). Size is the route's `max:30720`.
 */
final class AcceptedGalleryImage implements ValidationRule
{
    private const array TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            return;
        }

        if ($this->isHeic($value)) {
            $fail(__('HEIC photos cannot be processed yet. Export them as JPEG and upload again.'));

            return;
        }

        $size = @getimagesize((string) $value->getRealPath());

        if ($size === false || ! in_array($size[2], self::TYPES, true)) {
            $fail(__('Upload a JPEG, PNG or WebP image.'));

            return;
        }

        if ($size[0] * $size[1] > ImageRenderer::MAX_PIXELS) {
            $fail(__('This image has more than 50 megapixels. Scale it down and upload again.'));
        }
    }

    private function isHeic(UploadedFile $file): bool
    {
        if (in_array(strtolower($file->getClientOriginalExtension()), ['heic', 'heif'], true)
            || in_array(strtolower((string) $file->getClientMimeType()), ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'], true)) {
            return true;
        }

        $head = (string) file_get_contents((string) $file->getRealPath(), false, null, 0, 32);

        return substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heim', 'heis'], true);
    }
}
