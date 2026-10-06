<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

/**
 * What a handler event means to GameOps (spec §5.2). `Stopped` is TMT2's
 * `MATCH_STOP`: the match was stopped or aborted in TMT2 itself.
 */
enum HandlerReportKind: string
{
    case Progress = 'progress';
    case MapEnd = 'map_end';
    case MatchEnd = 'match_end';
    case Stopped = 'stopped';

    /** TMT2's `CHAT`: one all-chat line for the match room (spec A4.1). */
    case ChatLine = 'chat_line';
}
