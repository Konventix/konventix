<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Actions\RemindPickupOrders;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Fulfillment\PickupReminderClock;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Events\MessageQueued;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\Brand;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * F5c (D-COM-32): the day before the event, in the morning of the event's
 * own zone, everybody who still has goods to collect gets one reminder.
 * Local helpers are prefixed `pickupReminder*`.
 */
beforeEach(function (): void {
    Storage::fake('invoices');
    Queue::fake([SendQueuedMessage::class]);
});

/** A schedule for an event starting at `$wallClock` in `$timezone`, without the factory's clock-free defaults leaking in. */
function pickupReminderSchedule(string $eventId, string $wallClock, string $timezone, array $attributes = []): EventSchedule
{
    return EventSchedule::factory()->forEvent($eventId)->startingAt($wallClock, $timezone)->create($attributes);
}

/**
 * A paid pickup order of a buyer the mail pipeline can address, for an event
 * starting at `$wallClock` in `$timezone`; paid at `$paidAt`.
 *
 * @return array{0: Order, 1: OrderLine, 2: User, 3: string} order, goods line, buyer, event id
 */
function pickupReminderPaidOrder(Brand $brand, string $wallClock = '2026-11-20 16:00:00', string $timezone = 'Europe/Berlin', string $paidAt = '2026-11-10 12:00:00', ?User $buyer = null, ?string $eventId = null, int $quantity = 6): array
{
    test()->travelTo(CarbonImmutable::parse($paidAt, 'UTC'));

    $buyer ??= pickupCodeBuyer($brand);
    $eventId ??= (string) Str::ulid();

    if (! EventSchedule::withoutBrandScope()->where('event_id', $eventId)->exists()) {
        pickupReminderSchedule($eventId, $wallClock, $timezone);
    }

    [$order, $line] = pickupCodePaidOrder($brand, $buyer, $quantity, eventId: $eventId);

    return [$order, $line, $buyer, $eventId];
}

/** Runs the sweep at `$utc`, the way the scheduler does. */
function pickupReminderSweep(string $utc): void
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    test()->artisan('commerce:remind-pickups')->assertSuccessful();
}

/** @return list<SendMessageData> */
function pickupReminderMails(): array
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.pickup-reminder')
        ->map(fn (SendQueuedMessage $job): SendMessageData => $job->message)
        ->values()
        ->all();
}

/** The Prometheus text the process has recorded so far. */
function pickupReminderMetrics(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

function pickupReminderUnsaved(string $wallClock, string $timezone): EventSchedule
{
    return EventSchedule::factory()->startingAt($wallClock, $timezone)->make();
}

// --- the clock ------------------------------------------------------------

it('is due at nine in the morning of the day before, on the event\'s own clock', function (string $wallClock, string $timezone, string $dueUtc): void {
    $schedule = pickupReminderUnsaved($wallClock, $timezone);

    expect(PickupReminderClock::dueAt($schedule)->utc()->format('Y-m-d H:i'))->toBe($dueUtc);
})->with([
    'Berlin, winter time' => ['2026-11-20 16:00:00', 'Europe/Berlin', '2026-11-19 08:00'],
    'Berlin, summer time' => ['2026-07-10 16:00:00', 'Europe/Berlin', '2026-07-09 07:00'],
    'New York' => ['2026-11-20 16:00:00', 'America/New_York', '2026-11-19 14:00'],
    'Tokyo' => ['2026-11-20 16:00:00', 'Asia/Tokyo', '2026-11-19 00:00'],
    'Kolkata, a half-hour offset' => ['2026-11-20 16:00:00', 'Asia/Kolkata', '2026-11-19 03:30'],
    'an event just after midnight is still reminded the calendar day before' => ['2026-11-20 00:30:00', 'Europe/Berlin', '2026-11-19 08:00'],
    'an event late in the evening is reminded the calendar day before, not 24 hours before' => ['2026-11-20 23:30:00', 'Europe/Berlin', '2026-11-19 08:00'],
    // Berlin turns its clocks back in the night of Sunday 25 October 2026.
    'the day after the clocks went back' => ['2026-10-26 10:00:00', 'Europe/Berlin', '2026-10-25 08:00'],
    'the day the clocks go back (reminded on Saturday, still summer time)' => ['2026-10-25 14:00:00', 'Europe/Berlin', '2026-10-24 07:00'],
    // ... and forward in the night of Sunday 28 March 2027.
    'the day after the clocks went forward' => ['2027-03-29 10:00:00', 'Europe/Berlin', '2027-03-28 07:00'],
    'the day the clocks go forward (reminded on Saturday, still winter time)' => ['2027-03-28 14:00:00', 'Europe/Berlin', '2027-03-27 08:00'],
    // New York turns them back on Sunday 1 November 2026.
    'New York, the day after the clocks went back' => ['2026-11-02 10:00:00', 'America/New_York', '2026-11-01 14:00'],
]);

it('is due from the morning until the event starts, never for a cancelled or unknown event', function (): void {
    $schedule = pickupReminderUnsaved('2026-11-20 16:00:00', 'Europe/Berlin');
    $at = fn (string $utc): bool => PickupReminderClock::isDue($schedule, CarbonImmutable::parse($utc, 'UTC'));

    expect($at('2026-11-19 07:59:59'))->toBeFalse()
        ->and($at('2026-11-19 08:00:00'))->toBeTrue()
        ->and($at('2026-11-20 14:59:59'))->toBeTrue()
        // The event has started: 16:00 Berlin is 15:00 UTC.
        ->and($at('2026-11-20 15:00:00'))->toBeFalse()
        ->and($at('2026-11-25 12:00:00'))->toBeFalse();

    $cancelled = EventSchedule::factory()->startingAt('2026-11-20 16:00:00', 'Europe/Berlin')->cancelled()->make();
    $unknown = EventSchedule::factory()->make(['starts_at' => null, 'timezone' => null]);

    expect(PickupReminderClock::isDue($cancelled, CarbonImmutable::parse('2026-11-19 12:00:00', 'UTC')))->toBeFalse()
        ->and(PickupReminderClock::isDue($unknown, CarbonImmutable::parse('2026-11-19 12:00:00', 'UTC')))->toBeFalse()
        ->and(PickupReminderClock::dueAt($unknown))->toBeNull();
});

// --- the sweep --------------------------------------------------------------

it('reminds a guest once, at nine on the day before the event in the event\'s zone', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line, $buyer] = pickupReminderPaidOrder($brand);
    $code = $order->pickup_code;

    // Eight in the morning in Berlin: not yet.
    pickupReminderSweep('2026-11-19 06:59:00');
    expect(pickupReminderMails())->toBe([]);

    // Nine o'clock sharp.
    pickupReminderSweep('2026-11-19 08:00:00');
    [$message] = pickupReminderMails();
    $payload = $message->payload->toArray();
    $body = app(TemplateRenderer::class)->render($message)->body;

    expect($message->recipientId)->toBe($buyer->getKey())
        ->and($message->topicKey)->toBeNull()
        ->and($payload['pickupCode'])->toBe($code)
        ->and($payload['pickupPointName'])->toBe('Infopoint')
        ->and($payload['openLines'])->toBe([['label' => 'Club Mate', 'quantity' => 6]])
        ->and($payload['eventName'])->toBe('SX31')
        ->and($payload['eventStartsAt'])->toContain('16:00')->toContain('CET')
        ->and($message->attachments)->toHaveCount(1)
        ->and($message->attachments[0]->as)->toBe('pickup-code.png')
        ->and($message->attachments[0]->contentId)->toBe('pickup-code@konventix.invalid')
        ->and($body)->toContain($code)
        ->and($body)->toContain('Infopoint')
        ->and($body)->toContain('morgen')
        ->and($body)->toContain('6×')
        ->and($body)->toContain('verfällt')
        ->and($order->fresh()->pickup_reminder_sent_at?->utc()->format('Y-m-d H:i'))->toBe('2026-11-19 08:00');

    // Never again: not on the next tick, not in the evening, not on the day.
    pickupReminderSweep('2026-11-19 08:15:00');
    pickupReminderSweep('2026-11-19 21:00:00');
    pickupReminderSweep('2026-11-20 08:00:00');
    expect(pickupReminderMails())->toHaveCount(1)
        // ... and counted once (ADR-0059).
        ->and(pickupReminderMetrics())->toContain('konventix_pickup_reminders_total{brand="'.$brand->slug.'",outcome="sent"} 1');
});

it('reminds in English where the guest reads English', function (): void {
    $brand = fulfillmentBrand();
    $buyer = pickupCodeBuyer($brand, 'en');
    pickupReminderPaidOrder($brand, buyer: $buyer);

    pickupReminderSweep('2026-11-19 08:00:00');
    [$message] = pickupReminderMails();
    $body = app(TemplateRenderer::class)->render($message)->body;

    expect($message->recipientLocale)->toBe('en')
        ->and($body)->toContain('is tomorrow')
        ->and($body)->toContain('Still to collect')
        ->and($body)->toContain('forfeited');
});

it('asks each event\'s zone: nine in New York is not nine in Berlin', function (): void {
    $brand = fulfillmentBrand();
    pickupReminderPaidOrder($brand, '2026-11-20 16:00:00', 'America/New_York');

    // 08:00 UTC is 09:00 Berlin and 03:00 New York.
    pickupReminderSweep('2026-11-19 08:00:00');
    expect(pickupReminderMails())->toBe([]);

    // 14:00 UTC is 09:00 in New York.
    pickupReminderSweep('2026-11-19 14:00:00');
    expect(pickupReminderMails())->toHaveCount(1);
});

it('reminds an order paid early on the day before in a zone west of UTC', function (): void {
    $brand = fulfillmentBrand();
    // 12:00 UTC is 07:00 in New York, two hours before the 09:00 morning
    // (14:00 UTC): the order was paid before the reminder is due.
    [$order] = pickupReminderPaidOrder($brand, '2026-11-20 16:00:00', 'America/New_York', paidAt: '2026-11-19 12:00:00');

    pickupReminderSweep('2026-11-19 14:30:00');

    expect(pickupReminderMails())->toHaveCount(1)
        ->and($order->fresh()->pickup_reminder_sent_at)->not->toBeNull();
});

it('compares the payment with the morning as instants in zones on both sides of UTC', function (string $timezone, string $wallClock, string $paidAt, string $sweepAt, int $reminders): void {
    $brand = fulfillmentBrand();
    pickupReminderPaidOrder($brand, $wallClock, $timezone, paidAt: $paidAt);

    pickupReminderSweep($sweepAt);

    expect(pickupReminderMails())->toHaveCount($reminders);
})->with([
    // New York, due 14:00 UTC.
    'New York, paid 13:59 UTC, just before' => ['America/New_York', '2026-11-20 16:00:00', '2026-11-19 13:59:00', '2026-11-19 15:00:00', 1],
    'New York, paid 14:01 UTC, just after' => ['America/New_York', '2026-11-20 16:00:00', '2026-11-19 14:01:00', '2026-11-19 15:00:00', 0],
    // Tokyo, due 00:00 UTC on the 19th.
    'Tokyo, paid 23:59 UTC the evening before, before' => ['Asia/Tokyo', '2026-11-20 16:00:00', '2026-11-18 23:59:00', '2026-11-19 01:00:00', 1],
    'Tokyo, paid 00:01 UTC, just after' => ['Asia/Tokyo', '2026-11-20 16:00:00', '2026-11-19 00:01:00', '2026-11-19 01:00:00', 0],
    // Honolulu, UTC-10: due 19:00 UTC.
    'Honolulu, paid 18:30 UTC, before' => ['Pacific/Honolulu', '2026-11-20 16:00:00', '2026-11-19 18:30:00', '2026-11-19 20:00:00', 1],
]);

it('keeps nine o\'clock across the clock change', function (): void {
    $brand = fulfillmentBrand();
    // Monday 26 October 2026, the day after Berlin turned its clocks back.
    pickupReminderPaidOrder($brand, '2026-10-26 10:00:00', 'Europe/Berlin', paidAt: '2026-10-10 12:00:00');

    // Sunday 09:00 is CET now (UTC+1): 08:00 UTC. An hour earlier is not it.
    pickupReminderSweep('2026-10-25 07:59:00');
    expect(pickupReminderMails())->toBe([]);

    pickupReminderSweep('2026-10-25 08:00:00');
    expect(pickupReminderMails())->toHaveCount(1);
});

it('reminds nobody once the event has started', function (): void {
    $brand = fulfillmentBrand();
    pickupReminderPaidOrder($brand);

    // A sweep that never ran the day before cannot catch up after the start (15:00 UTC).
    pickupReminderSweep('2026-11-20 15:00:00');
    pickupReminderSweep('2026-11-21 08:00:00');

    expect(pickupReminderMails())->toBe([]);
});

it('catches up late on the day before, as long as the event has not started', function (): void {
    $brand = fulfillmentBrand();
    pickupReminderPaidOrder($brand);

    pickupReminderSweep('2026-11-19 21:00:00');

    expect(pickupReminderMails())->toHaveCount(1);
});

it('reminds nobody for a cancelled event', function (): void {
    $brand = fulfillmentBrand();
    [, , , $eventId] = pickupReminderPaidOrder($brand);
    EventSchedule::withoutBrandScope()->where('event_id', $eventId)->update(['cancelled_at' => now()]);

    pickupReminderSweep('2026-11-19 08:00:00');

    expect(pickupReminderMails())->toBe([]);
});

it('reminds nobody when everything is handed over, and only about what is left otherwise', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = pickupReminderPaidOrder($brand);
    [$otherOrder, $otherLine] = pickupReminderPaidOrder($brand, buyer: pickupCodeBuyer($brand), eventId: $order->event_id);
    [$thirdOrder, $thirdLine] = pickupReminderPaidOrder($brand, buyer: pickupCodeBuyer($brand), eventId: $order->event_id);

    app(HandOverLines::class)->handle($order, [$line->getKey() => 6]);
    app(HandOverLines::class)->handle($otherOrder, [$otherLine->getKey() => 2]);
    // The third order was refunded in full: nothing left to hand over either.
    CreditNoteLine::factory()->create(['order_line_id' => $thirdLine->getKey(), 'quantity' => 6]);

    pickupReminderSweep('2026-11-19 08:00:00');
    $mails = pickupReminderMails();

    expect($mails)->toHaveCount(1)
        ->and($mails[0]->payload->toArray()['openLines'])->toBe([['label' => 'Club Mate', 'quantity' => 4]])
        ->and($order->fresh()->pickup_reminder_sent_at)->toBeNull()
        ->and($otherOrder->fresh()->pickup_reminder_sent_at)->not->toBeNull()
        ->and($thirdOrder->fresh()->pickup_reminder_sent_at)->toBeNull();
});

it('reminds only paid pickup orders of the event', function (): void {
    $brand = fulfillmentBrand();
    [$paid, , , $eventId] = pickupReminderPaidOrder($brand);
    $buyer = pickupCodeBuyer($brand);

    $unpaid = pickupCodeOrder($brand, $buyer, eventId: $eventId);
    $refunded = pickupCodePaidOrder($brand, pickupCodeBuyer($brand), eventId: $eventId)[0];
    $refunded->forceFill(['status' => OrderStatus::Refunded])->save();
    $atOrganiser = pickupCodePaidOrder($brand, pickupCodeBuyer($brand), type: FulfillmentType::Pickup)[0];
    $otherEvent = pickupReminderPaidOrder($brand, '2026-12-20 16:00:00')[0];

    pickupReminderSweep('2026-11-19 08:00:00');

    expect(pickupReminderMails())->toHaveCount(1)
        ->and($paid->fresh()->pickup_reminder_sent_at)->not->toBeNull()
        ->and($unpaid->fresh()->pickup_reminder_sent_at)->toBeNull()
        ->and($refunded->fresh()->pickup_reminder_sent_at)->toBeNull()
        ->and($atOrganiser->fresh()->pickup_reminder_sent_at)->toBeNull()
        ->and($otherEvent->fresh()->pickup_reminder_sent_at)->toBeNull();
});

it('leaves an order paid after the reminder\'s morning to the mail it just got', function (): void {
    $brand = fulfillmentBrand();
    [, , , $eventId] = pickupReminderPaidOrder($brand);
    // Paid at 10:00 Berlin on the day before: its code mail went out an hour ago.
    $late = pickupReminderPaidOrder($brand, paidAt: '2026-11-19 09:00:00', eventId: $eventId, buyer: pickupCodeBuyer($brand))[0];

    pickupReminderSweep('2026-11-19 10:00:00');

    expect(pickupReminderMails())->toHaveCount(1)
        ->and($late->fresh()->pickup_reminder_sent_at)->toBeNull();
});

it('reminds every guest of the event once, and none of another brand\'s', function (): void {
    $brand = fulfillmentBrand();
    [, , , $eventId] = pickupReminderPaidOrder($brand);
    pickupReminderPaidOrder($brand, eventId: $eventId, buyer: pickupCodeBuyer($brand));
    pickupReminderPaidOrder($brand, eventId: $eventId, buyer: pickupCodeBuyer($brand));

    pickupReminderSweep('2026-11-19 08:00:00');
    pickupReminderSweep('2026-11-19 08:15:00');

    $recipients = array_map(fn (SendMessageData $message): ?string => $message->recipientId, pickupReminderMails());

    expect($recipients)->toHaveCount(3)->and(array_unique($recipients))->toHaveCount(3);
});

it('gives the stamp back when the mail threw, and keeps it when the guest cannot be written to', function (): void {
    $brand = fulfillmentBrand();
    [$order] = pickupReminderPaidOrder($brand);

    // The transport blew up after the message was accepted: the day is given
    // back, so the next tick tries again.
    $failing = true;
    Event::listen(MessageQueued::class, function () use (&$failing): void {
        if ($failing) {
            throw new LogicException('queue down');
        }
    });

    pickupReminderSweep('2026-11-19 08:00:00');
    expect($order->fresh()->pickup_reminder_sent_at)->toBeNull()
        ->and(pickupReminderMetrics())->toContain('outcome="failed"} 1');

    $failing = false;
    $before = count(pickupReminderMails());
    pickupReminderSweep('2026-11-19 08:15:00');
    pickupReminderSweep('2026-11-19 08:30:00');

    expect($order->fresh()->pickup_reminder_sent_at)->not->toBeNull()
        ->and(count(pickupReminderMails()) - $before)->toBe(1);

    // A guest with no address: refused, stamped, never retried into a loop.
    [$nameless] = pickupReminderPaidOrder($brand, buyer: User::factory()->create(), eventId: $order->event_id);
    $before = count(pickupReminderMails());
    pickupReminderSweep('2026-11-19 08:45:00');
    pickupReminderSweep('2026-11-19 09:00:00');

    expect($nameless->fresh()->pickup_reminder_sent_at)->not->toBeNull()
        ->and(count(pickupReminderMails()))->toBe($before)
        ->and(pickupReminderMetrics())->toContain('outcome="refused"} 1');
});

it('lets the system run the sweep and nobody else', function (): void {
    $brand = fulfillmentBrand();
    pickupReminderPaidOrder($brand);

    commerceAssertDenied(RemindPickupOrders::class);
});

it('is scheduled every quarter hour, offset from the other sweeps', function (): void {
    $entries = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'commerce:remind-pickups'));

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->expression)->toBe('11,26,41,56 * * * *')
        // A killed run frees its mutex after a quarter hour, not a day.
        ->and($entries->first()->expiresAt)->toBe(15);
});
