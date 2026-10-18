<?php

declare(strict_types=1);

namespace Konventix\Registration\Console;

use Illuminate\Console\Command;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\ExpireWaitlistOffers;

/**
 * Scheduled every fifteen minutes (RegistrationServiceProvider::boot):
 * lapsed offers release their held quota units, which re-triggers
 * promotion of the next entry (D-REG-12).
 *
 * Dispatches as `registration:expire-waitlist-offers` (ADR-0015 step 2 §2.4).
 */
class ExpireWaitlistOffersCommand extends Command
{
    protected $signature = 'registration:expire-waitlist-offers';

    protected $description = 'Expire lapsed waitlist offers and release their held quota units';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $expired = (int) $dispatcher->as(Actor::system('registration:expire-waitlist-offers'))->dispatch(ExpireWaitlistOffers::class);

        $this->info("Expired {$expired} lapsed waitlist offer(s).");

        return self::SUCCESS;
    }
}
