<?php

declare(strict_types=1);

namespace Konventix\Gallery\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Who may see a published gallery. A refusal is a 404, never a 403 (the
 * gallery's existence is not disclosed).
 */
#[TypeScript]
enum GalleryVisibility: string
{
    case Public = 'public';
    case Members = 'members';
    case Event = 'event';

    public function label(): string
    {
        return match ($this) {
            self::Public => __('Everyone'),
            self::Members => __('Members'),
            self::Event => __('Event participants'),
        };
    }
}
