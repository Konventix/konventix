<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Models\EventSummary;

/**
 * The two refusals every hand-made pause write shares (ruling 17 of the
 * board plan): an event that is over, and a pause Agenda owns.
 */
trait GuardsPauseWrites
{
    private function guardEventStillOn(string $brandId, string $eventId): void
    {
        $state = EventSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->value('state');

        if (in_array($state, ['concluded', 'cancelled', 'archived'], true)) {
            throw BoardWriteRefusedException::eventOver($eventId, (string) $state);
        }
    }

    private function guardHandEntered(CompetitionPause $pause): void
    {
        if ($pause->isFromAgenda()) {
            throw BoardWriteRefusedException::agendaOwnsPause($pause->id);
        }
    }
}
