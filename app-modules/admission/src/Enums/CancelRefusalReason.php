<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * Why `Actions\CancelCheckIn` refused an undo (entrance PWA design §5.4).
 */
enum CancelRefusalReason: string
{
    /** The server has no such scan for the brand, or the cancel id belongs to another scan. */
    case NotFound = 'not_found';

    /** The scan was recorded by another device, or by the console (no device). */
    case OtherDevice = 'other_device';

    /** More than `CancelCheckIn::WINDOW_SECONDS` between the scan and the undo request, by device timestamps. */
    case TooLate = 'too_late';

    /** The row is a rejected scan or a check-out; only accepted `in` rows can be undone. */
    case NotAccepted = 'not_accepted';

    /** The row was already cancelled under another cancel id. */
    case AlreadyCancelled = 'already_cancelled';
}
