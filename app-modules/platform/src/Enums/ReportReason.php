<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum ReportReason: string
{
    case Spam = 'spam';
    case Abuse = 'abuse';
    case PersonalRights = 'personal_rights';
    case Illegal = 'illegal';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Spam => __('Spam'),
            self::Abuse => __('Insult or harassment'),
            self::PersonalRights => __('Violates my personal rights'),
            self::Illegal => __('Illegal content'),
            self::Other => __('Something else'),
        };
    }
}
