<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

use Closure;
use Illuminate\Http\UploadedFile;

/**
 * The one rule set for a file entering a brand's media library (ADR-0035):
 * the console's upload form and the token API's `POST brands/{brand}/media`
 * (D-V1-03, amended) validate with exactly these, so the two doors cannot
 * drift apart.
 *
 * No `svg` (#252). The delivery route is unauthenticated and answers from the
 * brand's own origin, so an SVG accepted here is stored XSS against every
 * brand host and the console, and nothing in this application needs one:
 * brand logos, favicons and page images are all raster. `mimes` judges the
 * file's actual type, not the name it arrived under, so renaming an SVG to
 * .png does not get past it, on a real upload. A file that claims a raster
 * type also has to decode as one: `getimagesize()` reads the header, and
 * refusing here keeps the thumbnail step from being the first to notice (as
 * a 500).
 */
final class MediaUploadRules
{
    /** Kilobytes, as Laravel's `max` counts them. */
    public const int MAX_KILOBYTES = 10240;

    /**
     * @return list<string|Closure>
     */
    public static function file(): array
    {
        return [
            'required', 'file', 'max:'.self::MAX_KILOBYTES, 'mimes:jpg,jpeg,png,gif,webp,pdf',
            function (string $attribute, mixed $value, Closure $fail): void {
                if ($value instanceof UploadedFile
                    && str_starts_with((string) $value->getMimeType(), 'image/')
                    && @getimagesize($value->getRealPath()) === false) {
                    $fail(__('The file is not a valid image.'));
                }
            },
        ];
    }

    /**
     * @return list<string>
     */
    public static function altText(): array
    {
        return ['nullable', 'string', 'max:255'];
    }
}
