<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Konventix\Admission\Actions\QueueFirstLabel;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * A visitor's first check-in at the event creates their label job (#655,
 * D-BDG-01). Queued after commit like the presence projection: the door must
 * never wait on, or fail over, a label (ADR-0033), and a rolled-back scan
 * must not leave a job behind. Only `in` counts; the Action decides "first".
 */
final class QueueLabelOnFirstCheckIn implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    public function handle(AdmissionCheckedIn $event): void
    {
        if ($event->direction !== 'in') {
            return;
        }

        // The label, and the A6 where the rules give it the entrance route
        // (#759); each decides for itself, so a ticket with neither gets nothing.
        foreach ([BadgeMedium::Label, BadgeMedium::A6] as $medium) {
            app(ActionDispatcher::class)->as(Actor::system(LabelStationActor::NAME))->dispatch(
                QueueFirstLabel::class,
                $event->brandId,
                $event->eventId,
                $event->admissionId,
                $event->checkpointId,
                $event->checkInId,
                $medium,
            );
        }
    }
}
