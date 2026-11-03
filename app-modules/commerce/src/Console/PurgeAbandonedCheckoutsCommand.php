<?php

declare(strict_types=1);

namespace Konventix\Commerce\Console;

use Illuminate\Console\Command;
use Konventix\Commerce\Actions\PurgeAbandonedCheckouts;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Scheduled daily (`CommerceServiceProvider::registerSchedule()`): abandoned
 * checkouts older than thirty days are deleted with their lines, payment
 * attempts and cart (D-CHK-06, #649). Never one that holds money, an invoice
 * or a credit note — see `PurgeAbandonedCheckouts`.
 */
final class PurgeAbandonedCheckoutsCommand extends Command
{
    protected $signature = 'commerce:purge-abandoned-checkouts';

    protected $description = 'Delete abandoned checkouts older than the retention period, with their lines, payment attempts and cart (Commerce, D-CHK-06).';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var int $purged */
        $purged = $dispatcher->as(Actor::system('commerce:purge-abandoned-checkouts'))->dispatch(PurgeAbandonedCheckouts::class);

        $this->components->info(sprintf('Purged %d abandoned checkout(s) older than %d days.', $purged, AbandonedCheckouts::RETENTION_DAYS));

        return self::SUCCESS;
    }
}
