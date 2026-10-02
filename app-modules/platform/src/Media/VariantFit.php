<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

/**
 * How a variant is cut from the original: `square` crops the centre to a
 * square, `long-edge` scales the longer side down and keeps the shape.
 */
enum VariantFit: string
{
    case Square = 'square';
    case LongEdge = 'long-edge';
}
