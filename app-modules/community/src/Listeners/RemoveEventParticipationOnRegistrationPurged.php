<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Registration\Events\RegistrationPurged;

/**
 * Drops the participation row of a registration Registration deleted for
 * good (D-CHK-06). `ProjectEventParticipation` already removed it when the
 * checkout was cancelled; this covers a row that survived (module switched
 * on later, replay) so no id outlives its registration.
 *
 * The `Konventix\Registration\Events\` import is the sanctioned exception
 * (ADR-0004). Ungated like every removal.
 */
final class RemoveEventParticipationOnRegistrationPurged
{
    public function handle(RegistrationPurged $event): void
    {
        CommunityEventParticipation::withoutBrandScope()
            ->where('id', $event->registrationId)
            ->delete();
    }
}
