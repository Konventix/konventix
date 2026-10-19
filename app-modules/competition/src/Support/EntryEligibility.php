<?php

declare(strict_types=1);

namespace Konventix\Competition\Support;

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EligibleRegistration;

/**
 * §5.1's gate over a whole roster, asked by the entry form before
 * `EnterCompetition` so the captain gets one German sentence instead of the
 * Action's per-person cause (ADR-0015 step 4, R27). The Action asks the same
 * gate again per person; this is only the wording.
 */
final class EntryEligibility
{
    /**
     * @param  list<string>  $userIds
     */
    public function everyoneMayEnter(Competition $competition, array $userIds): bool
    {
        foreach ($userIds as $userId) {
            if (! EligibleRegistration::userMayEnter($competition->brand_id, $competition->event_id, $userId)) {
                return false;
            }
        }

        return true;
    }
}
