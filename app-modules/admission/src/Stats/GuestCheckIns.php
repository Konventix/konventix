<?php

declare(strict_types=1);

namespace Konventix\Admission\Stats;

/**
 * Guests checked in against guest tickets (#92 D3): crew admissions and
 * revoked ones are no guest tickets; checked in is a standing accepted `in`
 * on the day asked for, however often the guest went out again — "entered",
 * not "inside now".
 */
final readonly class GuestCheckIns
{
    public function __construct(
        public int $checkedIn,
        public int $issuedGuests,
    ) {}
}
