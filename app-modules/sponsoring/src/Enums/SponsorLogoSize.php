<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Enums;

/**
 * The "Sponsors" block's logo size (event sponsors design §5): a quiet row
 * of small logos, or a wall of large ones.
 */
enum SponsorLogoSize: string
{
    case Small = 'small';
    case Large = 'large';
}
