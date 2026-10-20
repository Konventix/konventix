<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

/** What the classifier made of one mail in the bounce mailbox (#562 §7.3). */
enum BounceKind: string
{
    case Hard = 'hard';
    case Soft = 'soft';
    /** A delay notice, a delivery report or an auto-reply: handled, no effect. */
    case Ignored = 'ignored';
    /** Not a bounce Konventix understands: moved to `Unrecognised`, no effect. */
    case Unrecognised = 'unrecognised';
}
