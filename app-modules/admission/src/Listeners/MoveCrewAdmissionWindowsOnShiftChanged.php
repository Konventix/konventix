<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\MoveCrewAdmissionWindows;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Staffing\Events\ShiftChanged;

/**
 * The second half of #134: a shift that moved in time carries the validity
 * window of its crew badges with it. `Konventix\Staffing\Events\ShiftChanged`
 * is imported from the sanctioned `Events\` sub-namespace (ADR-0004).
 */
final class MoveCrewAdmissionWindowsOnShiftChanged
{
    /**
     * Dispatched as `admission:crew-window` (ADR-0015 step 2); the dispatcher
     * is resolved here (`.ai/rules/listeners.md`).
     */
    public function handle(ShiftChanged $event): void
    {
        app(ActionDispatcher::class)
            ->as(Actor::system('admission:crew-window'))
            ->dispatch(MoveCrewAdmissionWindows::class, $event->shiftId, $event->brandId, $event->startsAt, $event->endsAt);
    }
}
