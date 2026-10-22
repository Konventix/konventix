<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

/**
 * The two places a block composition is edited: a brand's static page and
 * a footer column (operator-wide or one brand's own).
 */
enum BlockEditorSurface: string
{
    case Page = 'page';
    case FooterColumn = 'footer-column';
}
