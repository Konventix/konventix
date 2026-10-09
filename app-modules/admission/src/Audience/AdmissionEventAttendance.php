<?php

declare(strict_types=1);

namespace Konventix\Admission\Audience;

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Platform\Audience\EventAttendance;

/**
 * Admission's answer to Platform's `EventAttendance`: a standing entry scan
 * — accepted, not cancelled (`CheckIn::scopeStanding()`, D-ENT-06), direction
 * `in` — on an admission of the event whose holder is the person.
 *
 * Deliberately not `admission_event_presence`: that projection deletes a
 * row when hub access ends, and "was there" is for good. A ticket revoked
 * after the scan still counts — the person was admitted. Escapes the brand
 * scope (a console request or a queued job may ask) and filters on the ids
 * it is given.
 */
final class AdmissionEventAttendance implements EventAttendance
{
    public function attended(string $userId, string $eventId): bool
    {
        return CheckIn::withoutBrandScope()
            ->standing()
            ->where('check_ins.direction', 'in')
            ->whereIn('check_ins.admission_id', Admission::withoutBrandScope()
                ->select('admissions.id')
                ->where('admissions.event_id', $eventId)
                ->where('admissions.holder_user_id', $userId)
                ->toBase())
            ->exists();
    }
}
