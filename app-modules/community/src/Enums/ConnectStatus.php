<?php

declare(strict_types=1);

namespace Konventix\Community\Enums;

/**
 * Where a connection between two accounts stands (#655, D-BDG-04). Only
 * `Accepted` connects them: both appear in each other's contact list and see
 * each other's social handles (D-BDG-05). `Blocked` is the addressee ignoring
 * the requester; the requester cannot ask again.
 */
enum ConnectStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
    case Blocked = 'blocked';
}
