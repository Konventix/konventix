<?php

declare(strict_types=1);

namespace Konventix\Commerce\Console;

use Illuminate\Console\Command;
use Konventix\Commerce\Actions\ReclassifyAbandonedOrders;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The one-off of D-CHK-07 (#649): cart orders the checkout-grace sweep
 * cancelled before 0.37.0 that were abandoned checkouts become
 * `abandoned`. Run once per instance after the rollout, `--dry-run` first;
 * a second run changes nothing. See `ReclassifyAbandonedOrders` for which
 * orders qualify.
 */
final class ReclassifyAbandonedOrdersCommand extends Command
{
    protected $signature = 'commerce:reclassify-abandoned-orders
        {--dry-run : List the orders that would move without changing them}';

    protected $description = 'Move cancelled cart orders that were abandoned checkouts to the abandoned state (Commerce, D-CHK-07).';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $dryRun = $this->option('dry-run') === true;

        /** @var list<Order> $orders */
        $orders = $dispatcher->as(Actor::system('commerce:reclassify-abandoned-orders'))
            ->dispatch(ReclassifyAbandonedOrders::class, dryRun: $dryRun);

        if ($orders !== []) {
            $this->table(
                ['Order', 'Reference', 'Brand', 'Total', 'Placed at'],
                array_map(static fn (Order $order): array => [
                    $order->id,
                    SettlementInstructions::orderReference($order),
                    $order->brand_id,
                    $order->total_gross.' '.$order->currency,
                    $order->created_at?->toIso8601String() ?? '',
                ], $orders),
            );
        }

        $this->components->info($dryRun
            ? sprintf('Dry run: %d order(s) would move to abandoned; nothing was changed.', count($orders))
            : sprintf('Moved %d order(s) to abandoned.', count($orders)));

        return self::SUCCESS;
    }
}
