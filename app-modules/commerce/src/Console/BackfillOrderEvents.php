<?php

declare(strict_types=1);

namespace Konventix\Commerce\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Orders\OrderEventLink;

/**
 * Fills `orders.event_id` for orders placed before the column existed
 * (#359/#360, moved out of the migration by #450).
 *
 * Commerce's own data only: each registration order line's `settles_ref`
 * resolved through the `commerce_registration_events` read model (ruling R7);
 * the `binding_context` bag is never read (ADR-0066 D-CPL-06). Run
 * `registration:announce-standing` first so the read model knows registrations
 * that predate it. Product-only, multi-event and unknown-registration orders
 * stay null (ruling R3) — there is no Registration/Event read here (ADR-0004).
 *
 * Walks the orders by id in chunks and writes one UPDATE per event per
 * chunk, so no statement locks more than a chunk of rows. Idempotent: it only
 * ever considers rows whose `event_id` is still null, so a re-run finds
 * nothing it has already settled. Console, brand-less: every read goes
 * through the query builder (ADR-0010).
 */
final class BackfillOrderEvents extends Command
{
    protected $signature = 'commerce:backfill-order-events {--chunk=500 : Orders per batch}';

    protected $description = 'Fill orders.event_id from the registration lines of orders placed before the column existed (Commerce, #450).';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $filled = 0;

        DB::table('orders')
            ->whereNull('event_id')
            ->select('id')
            ->chunkById($chunk, function ($orders) use (&$filled): void {
                $ids = $orders->pluck('id')->all();

                $registrationIds = DB::table('order_lines')
                    ->whereIn('order_id', $ids)
                    ->where('settles_kind', 'registration')
                    ->get(['order_id', 'settles_ref'])
                    ->groupBy('order_id')
                    ->map(fn ($lines): array => $lines->pluck('settles_ref')->all());

                $byEvent = [];

                foreach ($registrationIds as $orderId => $orderRegistrationIds) {
                    $eventId = OrderEventLink::eventIdFor($orderRegistrationIds);

                    if ($eventId !== null) {
                        $byEvent[$eventId][] = $orderId;
                    }
                }

                foreach ($byEvent as $eventId => $orderIds) {
                    $filled += DB::table('orders')
                        ->whereIn('id', $orderIds)
                        ->whereNull('event_id')
                        ->update(['event_id' => $eventId]);
                }
            });

        $this->components->info(sprintf('Order event backfill complete: %d order(s) linked to an event.', $filled));

        return self::SUCCESS;
    }
}
