<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Konventix\Messaging\Sending\ResolveBrandTimezone;

/**
 * The zone a notice's wall clock is read in: the brand's (Messaging's own
 * setting, the one the digest quiet hours use), or the application zone for
 * a notice without a brand. The night pause (D-ESC-04) and the 08:00 summary
 * (D-NTF-07) both count in it.
 */
final class NoticeTimezone
{
    public function __construct(private readonly ResolveBrandTimezone $brandTimezone) {}

    public function for(?string $brandId): string
    {
        return $brandId === null
            ? (string) config('app.timezone')
            : $this->brandTimezone->handle($brandId);
    }
}
