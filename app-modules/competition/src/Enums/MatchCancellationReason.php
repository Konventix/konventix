<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * Why an announced match was taken back (GameOps design §9.3, D-GOP-11).
 */
enum MatchCancellationReason: string
{
    /** A redraw deleted the match (`ResetStage`, `RegenerateBracket`). */
    case Redrawn = 'redrawn';

    /** A correction emptied one of its slots before it was played. */
    case SideRemoved = 'side_removed';

    /** A correction voided it; a new announcement follows. */
    case Voided = 'voided';

    /** Its competition was cancelled while it was still to be played. */
    case Cancelled = 'cancelled';
}
