<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Konventix\Admission\Actions\ExpireFirstLabel;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * A door check-in was undone (#655, D-BDG-01): the visitor did not come in,
 * so the label still waiting for them is not worth printing. Only when no
 * other standing check-in backs the entry (`remainsCheckedIn`): then the
 * person is inside after all and keeps their label. Queued after commit like
 * the other listeners of the event.
 */
final class ExpireFirstLabelOnCheckInCancelled implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    public function handle(AdmissionCheckInCancelled $event): void
    {
        if ($event->remainsCheckedIn) {
            return;
        }

        app(ActionDispatcher::class)->as(Actor::system(LabelStationActor::NAME))->dispatch(
            ExpireFirstLabel::class,
            $event->brandId,
            $event->admissionId,
        );
    }
}
