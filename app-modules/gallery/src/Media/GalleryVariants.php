<?php

declare(strict_types=1);

namespace Konventix\Gallery\Media;

use Konventix\Platform\Media\VariantFit;
use Konventix\Platform\Media\VariantSpec;

/**
 * The two renditions every gallery image gets (spec): a 360 px square thumb
 * and a large one at 2048 px on the long edge.
 */
final class GalleryVariants
{
    public const THUMB = 'thumb';

    public const LARGE = 'large';

    /** What delivery tells the browser: private, five minutes. */
    public const CACHE = 'private, max-age=300';

    /**
     * @return list<VariantSpec>
     */
    public static function specs(): array
    {
        return [new VariantSpec(self::THUMB, VariantFit::Square, 360), new VariantSpec(self::LARGE, VariantFit::LongEdge, 2048)];
    }
}
