<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum CommentState: string
{
    case Visible = 'visible';
    case Pending = 'pending';
    case Hidden = 'hidden';
    case Removed = 'removed';
}
