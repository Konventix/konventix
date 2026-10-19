<?php

declare(strict_types=1);

namespace Konventix\Competition\Support;

use Konventix\Competition\Models\ParticipantProfile;

/**
 * Display names for people a page already has in hand (ADR-0015 step 4,
 * R27): the linked-account refusal names the teammates the exception
 * carries. A controller may not call a model, so it asks here; the rule is
 * `ParticipantProfile::displayNamesFor()`'s (erased people read as a dash).
 */
final class ParticipantNames
{
    /**
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function for(array $userIds): array
    {
        return ParticipantProfile::displayNamesFor($userIds);
    }
}
