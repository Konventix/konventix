<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

enum ReactionTarget: string
{
    case Subject = 'subject';
    case Comment = 'comment';
}
