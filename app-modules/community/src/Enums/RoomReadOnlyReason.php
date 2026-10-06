<?php

declare(strict_types=1);

namespace Konventix\Community\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Why a room's composer is shut, for the wall to branch on (spec A6):
 * the event closed it, a moderator locked it, or the subject no longer
 * takes lines. Closed outranks locked outranks read-only.
 */
#[TypeScript]
enum RoomReadOnlyReason: string
{
    case Closed = 'closed';
    case Locked = 'locked';
    case ReadOnly = 'read_only';
}
