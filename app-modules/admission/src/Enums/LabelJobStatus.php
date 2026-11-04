<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * The label job lifecycle (#655): pending -> fetched -> printed | failed, and
 * pending/fetched -> expired after thirty minutes.
 */
enum LabelJobStatus: string
{
    case Pending = 'pending';
    case Fetched = 'fetched';
    case Printed = 'printed';
    case Failed = 'failed';
    case Expired = 'expired';

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Fetched;
    }
}
