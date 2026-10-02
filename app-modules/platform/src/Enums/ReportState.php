<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

use Spatie\LaravelTypeScript\Attributes\TypeScript;

#[TypeScript]
enum ReportState: string
{
    case Open = 'open';
    case Upheld = 'upheld';
    case Dismissed = 'dismissed';
}
