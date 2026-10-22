<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\Concerns\LocksMoneyRowsInOneOrder;
use Konventix\Commerce\Data\PickupLineData;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\PickupReminderSent;
use Konventix\Commerce\Fulfillment\PickupMails;
use Konventix\Commerce\Fulfillment\PickupReminderClock;
use Konventix\Commerce\Fulfillment\PickupStanding;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Throwable;

/**
 * The pickup reminder (F5c, D-COM-32): the day before the event, at 09:00 in
 * the event's zone, everybody who still has goods to collect gets
 * `commerce.pickup-reminder` — the code again, the pickup point, what is left,
 * the forfeit note.
 *
 * **Which events.** Those Commerce's schedule read model
 * (`commerce_event_schedules`) says start within the lead time and have not
 * been cancelled; `PickupReminderClock` decides the exact morning in the
 * event's zone, DST-safe. The sweep narrows in SQL to a superset and asks the
 * clock again per event.
 *
 * **Which orders.** Paid `pickup_at_event` orders of that event that still
 * have a unit left to hand over (`PickupStanding`: a handed-over line and a
 * line a refund credited back in full are not open), have a payer to write
 * to, and were paid **before** the reminder's morning: an order paid after it
 * got its code mail within the day, and a second mail an hour later would
 * only repeat it. An event that already started reminds nobody.
 *
 * **Exactly once per order, hence once per guest.** `orders.pickup_reminder_sent_at`
 * is set under the order's row lock before the mail is queued, so two
 * overlapping runs cannot both send; an organiser who moves the date later
 * does not re-arm it (the guest was told the date that stood). A send that
 * *threw* gives the stamp back, so the next tick tries again; one that was
 * refused (the payer has no address) keeps it — a reminder is a courtesy and
 * must not be retried into a loop.
 *
 * An inner Action (ADR-0015 step 4): the scheduler's `commerce:remind-pickups`
 * dispatches it as the system actor of that name; no person may. Core module,
 * never gated: Commerce runs for every brand.
 */
final class RemindPickupOrders implements AuthorizesRows, AuthorizingAction
{
    use LocksMoneyRowsInOneOrder;
    use SystemOnly;

    /**
     * The widest an event's start can be from `now` while its reminder is
     * due: the morning of the day before is up to 39 hours ahead of an event
     * at the end of its day; clock offsets add 14 hours on either side.
     */
    private const int LEAD_HOURS = 39 + 14;

    private const int ZONE_SLACK_HOURS = 14;

    public function __construct(private readonly PickupMails $mails, private readonly PickupStanding $standing) {}

    /**
     * @return int how many reminders were handed to Messaging
     */
    public function handle(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $sent = 0;

        foreach ($this->dueSchedules($now) as $schedule) {
            $dueAt = PickupReminderClock::dueAt($schedule);

            if ($dueAt === null) {
                continue;
            }

            foreach ($this->candidateOrders($schedule, $dueAt) as $order) {
                if ($this->remind($order, $dueAt)) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /**
     * @return iterable<EventSchedule>
     */
    private function dueSchedules(CarbonInterface $now): iterable
    {
        // `starts_at` is wall clock in its own zone: compare it to `now` on
        // the widest clocks on either side, and let the clock decide exactly.
        $earliest = $now->copy()->utc()->subHours(self::ZONE_SLACK_HOURS)->format('Y-m-d H:i:s');
        $latest = $now->copy()->utc()->addHours(self::LEAD_HOURS)->format('Y-m-d H:i:s');

        foreach (EventSchedule::withoutBrandScope()
            ->whereNull('cancelled_at')
            ->whereNotNull('starts_at')
            ->whereNotNull('timezone')
            ->whereBetween('starts_at', [$earliest, $latest])
            ->orderBy('id')
            ->lazyById() as $schedule) {
            if (PickupReminderClock::isDue($schedule, $now)) {
                yield $schedule;
            }
        }
    }

    /**
     * A superset of the orders to remind: paid pickup orders of the event
     * that were paid before the morning and have not been reminded. Whether
     * anything is left to hand over is `remind()`'s answer, under the lock.
     *
     * @return iterable<Order>
     */
    private function candidateOrders(EventSchedule $schedule, CarbonInterface $dueAt): iterable
    {
        return Order::withoutBrandScope()
            ->where('brand_id', $schedule->brand_id)
            ->where('event_id', $schedule->event_id)
            ->where('fulfillment_type', FulfillmentType::PickupAtEvent->value)
            ->where('status', OrderStatus::Paid->value)
            ->whereNull('pickup_reminder_sent_at')
            ->whereNotNull('pickup_code')
            ->whereNotNull('payer_user_id')
            // `paid_at` is stored in UTC and a bound Carbon is written as its own
            // wall clock: the event-zone `$dueAt` has to be converted first, or
            // west of UTC an order paid early on the day before is never found.
            ->where('paid_at', '<=', $dueAt->copy()->utc())
            // Orders collected in full drop out here, so a long window does not
            // re-read them every tick; a line a refund credited back in full
            // keeps its status and is settled under the lock.
            ->whereExists(static fn (QueryBuilder $lines): QueryBuilder => $lines
                ->selectRaw('1')
                ->from('order_lines')
                ->whereColumn('order_lines.order_id', 'orders.id')
                ->whereIn('order_lines.fulfillment_status', [FulfillmentStatus::Paid->value, FulfillmentStatus::Prepared->value]))
            ->lazyById();
    }

    private function remind(Order $candidate, CarbonInterface $dueAt): bool
    {
        $openLines = null;

        $order = DB::transaction(function () use ($candidate, $dueAt, &$openLines): ?Order {
            $locked = $this->lockOrder((string) $candidate->getKey());

            if ($locked === null
                || $locked->status !== OrderStatus::Paid
                || $locked->pickup_reminder_sent_at !== null
                || $locked->pickup_code === null
                || $locked->paid_at === null
                || $locked->paid_at->greaterThan($dueAt)) {
                return null;
            }

            $openLines = array_values(array_filter(
                $this->standing->linesFor([$locked])[(string) $locked->getKey()],
                static fn (PickupLineData $line): bool => $line->leftQuantity > 0,
            ));

            if ($openLines === []) {
                // Everything is collected, or credited back: nothing to remind of.
                return null;
            }

            $locked->forceFill(['pickup_reminder_sent_at' => now()])->save();

            return $locked;
        });

        if ($order === null || $openLines === null) {
            return false;
        }

        try {
            $sent = $this->mails->sendReminder($order, $openLines);

            event(new PickupReminderSent((string) $order->getKey(), (string) $order->brand_id, $sent ? PickupReminderSent::SENT : PickupReminderSent::REFUSED));

            return $sent;
        } catch (Throwable $exception) {
            // A mail that threw is a mail that did not go: give the stamp
            // back so the next tick tries again, and report it.
            Order::withoutBrandScope()->whereKey($order->getKey())->update(['pickup_reminder_sent_at' => null]);

            Log::error('Pickup reminder failed; it will be tried again.', [
                'order_id' => $order->getKey(),
                'reason' => $exception->getMessage(),
            ]);
            report($exception);

            event(new PickupReminderSent((string) $order->getKey(), (string) $order->brand_id, PickupReminderSent::FAILED));

            return false;
        }
    }
}
