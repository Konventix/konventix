<?php

declare(strict_types=1);

namespace Konventix\Gallery\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum GalleryState: string
{
    case Draft = 'draft';
    case Published = 'published';
}
