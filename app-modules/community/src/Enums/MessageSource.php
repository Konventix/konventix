<?php

declare(strict_types=1);

namespace Konventix\Community\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a room line came from (spec A3.3, D-CHT-04): typed on the web, said
 * in the game server's all-chat, or written from the match timeline. The
 * rules differ per source — see `PostMessage`, `RecordGameLine`,
 * `RecordSystemLine`.
 */
#[TypeScript]
enum MessageSource: string
{
    case Web = 'web';
    case Game = 'game';
    case System = 'system';
}
