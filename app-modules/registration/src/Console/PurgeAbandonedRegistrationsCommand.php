<?php

declare(strict_types=1);

namespace Konventix\Registration\Console;

use Illuminate\Console\Command;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\PurgeAbandonedRegistrations;

/**
 * Scheduled daily (RegistrationServiceProvider::boot): deletes the
 * registrations of checkouts abandoned more than thirty days ago (D-CHK-06).
 *
 * Dispatches as `registration:purge-abandoned` (ADR-0015).
 */
class PurgeAbandonedRegistrationsCommand extends Command
{
    protected $signature = 'registration:purge-abandoned';

    protected $description = 'Delete registrations of checkouts abandoned more than 30 days ago';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $purged = (int) $dispatcher->as(Actor::system('registration:purge-abandoned'))->dispatch(PurgeAbandonedRegistrations::class);

        $this->info("Purged {$purged} abandoned registration(s).");

        return self::SUCCESS;
    }
}
