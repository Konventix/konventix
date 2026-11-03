<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

use Carbon\CarbonImmutable;

/**
 * Who is on call for an operator at an instant (D-NTF-10): the target of a
 * chain stage with "on call" switched on, resolved when the stage fires.
 * Several people may be on call at once; an empty list is a gap in the plan
 * (D-NTF-11: the stage counts as reached with nobody, and the next stage
 * follows at once).
 *
 * Bound to `Notices\StoredOnCallRoster`, the operator's weekly pattern
 * plus overrides (#649 AP6).
 */
interface OnCallRoster
{
    /**
     * @return list<string> account ids
     */
    public function usersOnCall(string $operatorId, CarbonImmutable $at): array;
}
