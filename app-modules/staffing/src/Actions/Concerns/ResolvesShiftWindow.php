<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions\Concerns;

use Carbon\CarbonImmutable;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Models\EventSummary;

/**
 * Turns a submitted wall-clock window into UTC instants and checks it
 * against the event's span, for `CreateShift` and `UpdateShift`.
 */
trait ResolvesShiftWindow
{
    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} instants
     */
    private function window(EventSummary $event, ShiftInput $input): array
    {
        $tz = $event->eventTimezone();
        $start = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s', $input->startsAt, $tz) ?: throw ShiftOutsideEventSpan::for($event->event_id);
        $end = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s', $input->endsAt, $tz) ?: throw ShiftOutsideEventSpan::for($event->event_id);

        if ($end <= $start) {
            throw ShiftOutsideEventSpan::for($event->event_id);
        }

        if ($event->starts_at !== null && $event->ends_at !== null) {
            // A shift may start a little before doors and end after: one day of slack each side for build-up and teardown.
            if ($start < $event->starts_at->subDay() || $end > $event->ends_at->addDay()) {
                throw ShiftOutsideEventSpan::for($event->event_id);
            }
        }

        return [$start->utc(), $end->utc()];
    }
}
