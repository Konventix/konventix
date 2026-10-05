<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a chat room hangs off (ADR-0078). The values are the ones
 * `community_rooms.subject_type` has always stored (ADR-0067), so moving the
 * enum from Community to Platform needs no data change. `MatchRoom` and not
 * `Match`: `match` is a PHP keyword as a case name in expressions.
 */
#[TypeScript]
enum RoomSubjectKind: string
{
    case Event = 'event';
    case Competition = 'competition';
    case MatchRoom = 'match';
}
