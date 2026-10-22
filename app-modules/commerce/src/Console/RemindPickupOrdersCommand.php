<?php

declare(strict_types=1);

namespace Konventix\Commerce\Console;

use Illuminate\Console\Command;
use Konventix\Commerce\Actions\RemindPickupOrders;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The day-before pickup reminder (F5c, D-COM-32), scheduled every fifteen
 * minutes (`CommerceServiceProvider::registerSchedule()`). Fifteen rather
 * than hourly because 09:00 is a wall-clock moment in each event's own zone:
 * a guest is reminded within a quarter of an hour of nine in the morning of
 * the event's world, whichever zone that is. The sweep is a few indexed
 * reads when no event is due, and idempotent when one is — every order
 * carries its own stamp.
 */
final class RemindPickupOrdersCommand extends Command
{
    protected $signature = 'commerce:remind-pickups';

    protected $description = 'Send the day-before reminder to guests who still have pre-ordered goods to collect at an event (Commerce).';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var int $reminded */
        $reminded = $dispatcher->as(Actor::system('commerce:remind-pickups'))->dispatch(RemindPickupOrders::class);

        $this->components->info("Sent {$reminded} pickup reminder(s).");

        return self::SUCCESS;
    }
}
