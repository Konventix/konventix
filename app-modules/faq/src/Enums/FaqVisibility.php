<?php

declare(strict_types=1);

namespace Konventix\Faq\Enums;

/**
 * Who may read a question: everybody, or only signed-in members of the brand.
 */
enum FaqVisibility: string
{
    case Public = 'public';
    case Members = 'members';
}
