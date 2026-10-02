<?php

declare(strict_types=1);

namespace Konventix\Gallery\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum ImageProcessingState: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Failed = 'failed';
}
