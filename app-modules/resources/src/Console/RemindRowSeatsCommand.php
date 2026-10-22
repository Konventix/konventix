<?php

declare(strict_types=1);

namespace Konventix\Resources\Console;

use Illuminate\Console\Command;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Resources\Actions\RemindRowSeats;

/**
 * The row-seat reminders (#614, D-RES-13), scheduled every fifteen minutes
 * (`ResourcesServiceProvider::registerSchedule()`). Fifteen rather than hourly
 * because 09:00 is a wall-clock moment in each event's own zone: a holder is
 * reminded within a quarter of an hour of nine in the morning of the event's
 * world, whichever zone that is. The sweep is a few indexed reads when no event
 * is due, and idempotent when one is — every claim, person and stage has its
 * receipt. The work is `Actions\RemindRowSeats`, dispatched as
 * `resources:row-reminders`; this class is the console wrapper.
 */
final class RemindRowSeatsCommand extends Command
{
    protected $signature = 'resources:remind-row-seats';

    protected $description = 'Remind the holders of row tickets who have not picked a seat, and buyers with tickets not handed on, seven days and one day before the event (Resources).';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var int $reminded */
        $reminded = $dispatcher->as(Actor::system('resources:row-reminders'))->dispatch(RemindRowSeats::class);

        $this->components->info("Sent {$reminded} row seat reminder(s).");

        return self::SUCCESS;
    }
}
