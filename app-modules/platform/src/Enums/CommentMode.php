<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum CommentMode: string
{
    case Off = 'off';
    case Open = 'open';
    case Premoderated = 'premoderated';

    public function label(): string
    {
        return match ($this) {
            self::Off => __('Comments off'),
            self::Open => __('Comments visible at once'),
            self::Premoderated => __('Comments visible after approval'),
        };
    }
}
