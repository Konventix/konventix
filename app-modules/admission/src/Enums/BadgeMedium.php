<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * What a badge issuance put in the visitor's hand (#759, D-BDG-25): the
 * thermal label, or the A6 sheet. A reprint is judged per medium.
 */
enum BadgeMedium: string
{
    case Label = 'label';
    case A6 = 'a6';
}
