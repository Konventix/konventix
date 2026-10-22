<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Konventix\Commerce\Actions\CancelOverdueBankTransferOrders;
use Konventix\Commerce\Actions\CancelUncollectedOnSiteOrders;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Actions\SendSettlementInstructions;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #359 (T5): the operator's follow-up on orders that wait for a transfer or a
 * door payment — one reminder per calendar day, a later due day, and the bulk
 * cancels. Helpers prefixed `followUp*` (Pest helpers are process-global).
 */
function followUpUrl(Order $order, string $path): string
{
    return "http://admin.commerce.test/admin/orders/{$order->id}/{$path}";
}

/** A pending order with a pending payment on `$provider` and a payer who can be mailed. */
function followUpOrder(Brand $brand, string $provider = SettlementAccount::PROVIDER_BANK_TRANSFER, ?string $dueOn = '2026-10-20', array $attributes = []): Order
{
    $order = deferredInvoiceOrder(payer: orderMailsRecipient($brand->id));
    $order->forceFill(['settlement_due_on' => $dueOn, ...$attributes])->save();
    $account = $provider === SettlementAccount::PROVIDER_BANK_TRANSFER
        ? (SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->where('provider', $provider)->first()
            ?? SettlementAccount::factory()->bankTransfer()->create(['brand_id' => $brand->id]))
        : null;
    deferredPendingPayment($order, $provider, $account);

    return $order->refresh();
}

function followUpReminders(): int
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === SendSettlementInstructions::TEMPLATE_REMINDER)
        ->count();
}

/** What a scheduled callback is: its closure/job class names, via reflection. */
function followUpCallbackLabel(CallbackEvent $event): string
{
    $callback = (new ReflectionProperty(CallbackEvent::class, 'callback'))->getValue($event);
    $parts = [];

    if ($callback instanceof Closure) {
        $reflection = new ReflectionFunction($callback);
        $parts[] = $reflection->getName().' '.($reflection->getClosureScopeClass()?->getName() ?? '');

        foreach ($reflection->getStaticVariables() as $value) {
            $parts[] = is_object($value) ? $value::class : (is_scalar($value) ? (string) $value : '');
        }
    } elseif (is_object($callback)) {
        $parts[] = $callback::class;
    } elseif (is_string($callback)) {
        $parts[] = $callback;
    }

    return implode(' ', $parts);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-11 10:00:00');
    Storage::fake('invoices');
    Queue::fake([SendQueuedMessage::class]);
});

it('sends one reminder per calendar day and audits it', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $order = followUpOrder($brand);

    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertRedirect()->assertSessionHasNoErrors();

    expect(followUpReminders())->toBe(1)
        ->and($order->refresh()->settlement_reminded_at?->toIso8601String())->toBe(now()->toIso8601String());

    $audit = AuditLogEntry::query()->where('action', 'commerce.order.payment-reminded')->sole();
    expect($audit->subject_id)->toBe($order->id)
        ->and($audit->actor_user_id)->toBe($admin->id);

    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertSessionHasErrors('order');
    expect(followUpReminders())->toBe(1);

    Carbon::setTestNow('2026-10-12 10:00:00');
    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertSessionHasNoErrors();
    expect(followUpReminders())->toBe(2);
});

it('counts the reminder day in the brand timezone', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Pacific/Auckland',
    ));
    $order = followUpOrder($brand);

    // 23:00 UTC on the 10th is noon on the 11th in Auckland; 02:00 UTC on the
    // 11th is the afternoon of the same Auckland day, though not the same UTC day.
    Carbon::setTestNow('2026-10-10 23:00:00');
    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertSessionHasNoErrors();

    Carbon::setTestNow('2026-10-11 02:00:00');
    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertSessionHasErrors('order');

    expect(followUpReminders())->toBe(1);
});

it('reminds only an order that waits for a bank transfer', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $door = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null);
    $paid = followUpOrder($brand);
    $paid->forceFill(['status' => OrderStatus::Paid])->save();
    Payment::withoutBrandScope()->where('order_id', $paid->id)->update(['status' => PaymentStatus::Succeeded->value]);

    $this->actingAs($admin)->post(followUpUrl($door, 'remind'))->assertSessionHasErrors('order');
    $this->actingAs($admin)->post(followUpUrl($paid, 'remind'))->assertSessionHasErrors('order');

    expect(followUpReminders())->toBe(0)
        ->and($door->refresh()->settlement_reminded_at)->toBeNull()
        ->and(AuditLogEntry::query()->where('action', 'commerce.order.payment-reminded')->count())->toBe(0);
});

it('gives the day back when the payer cannot be mailed', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $order = followUpOrder($brand);
    $order->forceFill(['payer_user_id' => null])->save();

    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertSessionHasErrors('order');

    expect($order->refresh()->settlement_reminded_at)->toBeNull();
});

it('gives the day back when the reminder mail throws, so the operator can retry (#359)', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $order = followUpOrder($brand);

    Queue::swap(new class(app()) extends QueueFake
    {
        public function push($job, $data = '', $queue = null): never
        {
            throw new LogicException('queue down');
        }

        public function pushOn($queue, $job, $data = ''): never
        {
            throw new LogicException('queue down');
        }
    });

    // A form error on the order, not a 500; the failure itself is reported.
    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))
        ->assertInvalid(['order' => 'could not be sent. Try again']);

    expect($order->refresh()->settlement_reminded_at)->toBeNull()
        ->and(AuditLogEntry::query()->where('action', 'commerce.order.payment-reminded')->count())->toBe(0);

    Queue::swap(new QueueFake(app(), [SendQueuedMessage::class]));
    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertRedirect()->assertSessionHasNoErrors();

    expect($order->refresh()->settlement_reminded_at)->not->toBeNull();
});

it('extends the deadline to today or later, audits it and sends no mail', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $order = followUpOrder($brand, dueOn: '2026-10-05');

    $this->actingAs($admin)->post(followUpUrl($order, 'extend-deadline'), ['dueOn' => '2026-10-10'])
        ->assertSessionHasErrors('dueOn');
    expect($order->refresh()->settlement_due_on?->toDateString())->toBe('2026-10-05');

    $this->actingAs($admin)->post(followUpUrl($order, 'extend-deadline'), ['dueOn' => 'next week'])
        ->assertSessionHasErrors('dueOn');

    $this->actingAs($admin)->post(followUpUrl($order, 'extend-deadline'), ['dueOn' => '2026-10-11'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $audit = AuditLogEntry::query()->where('action', 'commerce.order.settlement-deadline-extended')->sole();
    expect($order->refresh()->settlement_due_on?->toDateString())->toBe('2026-10-11')
        ->and($audit->context)->toBe(['from' => '2026-10-05', 'to' => '2026-10-11'])
        ->and(Queue::pushed(SendQueuedMessage::class))->toHaveCount(0);
});

it('puts a date refusal on the dueOn field in German too (#359)', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $order = followUpOrder($brand, dueOn: '2026-10-05');
    $door = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null);
    $admin->forceFill(['locale' => 'de'])->save();

    $this->actingAs($admin)->post(followUpUrl($order, 'extend-deadline'), ['dueOn' => '2026-10-10'])
        ->assertSessionHasErrors(['dueOn' => 'Gib ein Datum ein, das nicht in der Vergangenheit liegt.'])
        ->assertSessionDoesntHaveErrors('order');

    $this->actingAs($admin)->post(followUpUrl($door, 'extend-deadline'), ['dueOn' => '2026-10-30'])
        ->assertSessionHasErrors('order')
        ->assertSessionDoesntHaveErrors('dueOn');
});

it('extends only a bank-transfer order', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $door = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null);

    $this->actingAs($admin)->post(followUpUrl($door, 'extend-deadline'), ['dueOn' => '2026-10-30'])
        ->assertSessionHasErrors('order');

    expect($door->refresh()->settlement_due_on)->toBeNull();
});

it('lists the overdue bank-transfer orders of the brand before cancelling them', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $overdue = followUpOrder($brand, dueOn: '2026-10-08');
    followUpOrder($brand, dueOn: '2026-10-11');
    followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, '2026-10-01');

    $rows = $this->actingAs($admin)->getJson('http://admin.commerce.test/admin/orders/overdue-bank-transfers')
        ->assertOk()
        ->json('orders');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($overdue->id)
        ->and($rows[0]['daysOverdue'])->toBe(3)
        ->and($rows[0]['totalGross'])->toBe('119.00');
});

it('cancels every overdue bank-transfer order of the brand and reports what it skipped', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $overdue = followUpOrder($brand, dueOn: '2026-10-08');
    $alsoOverdue = followUpOrder($brand, dueOn: '2026-10-01');
    $dueToday = followUpOrder($brand, dueOn: '2026-10-11');
    $door = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, '2026-10-01');
    $foreign = Brand::factory()->for(Operator::factory()->create())->create();
    $strangers = followUpOrder($foreign, dueOn: '2026-10-01');
    $strangers->forceFill(['brand_id' => $foreign->id])->save();

    $previewed = collect($this->actingAs($admin)->getJson('http://admin.commerce.test/admin/orders/overdue-bank-transfers')->json('orders'))->pluck('id')->all();

    $this->actingAs($admin)->post('http://admin.commerce.test/admin/orders/cancel-overdue', ['orderIds' => $previewed])
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.bulkCancel.cancelled', 2)
        ->assertSessionHas('inertia.flash_data.bulkCancel.skipped', 0);

    expect($overdue->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($alsoOverdue->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($dueToday->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($door->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($strangers->refresh()->status)->toBe(OrderStatus::Pending);
});

it('cancels only the previewed orders, and reports one that stopped being overdue as skipped (#359)', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $previewed = followUpOrder($brand, dueOn: '2026-10-08');
    $extended = followUpOrder($brand, dueOn: '2026-10-07');
    $paid = followUpOrder($brand, dueOn: '2026-10-06');
    // Became overdue after the operator opened the dialog: not on the list.
    $newcomer = followUpOrder($brand, dueOn: '2026-10-09');

    $ids = [$previewed->id, $extended->id, $paid->id];

    $extended->forceFill(['settlement_due_on' => '2026-10-30'])->save();
    $paid->forceFill(['status' => OrderStatus::Paid])->save();

    $this->actingAs($admin)->post('http://admin.commerce.test/admin/orders/cancel-overdue', ['orderIds' => [...$ids, '01J0000000000000000000FFFF']])
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.bulkCancel.cancelled', 1)
        ->assertSessionHas('inertia.flash_data.bulkCancel.skipped', 2);

    expect($previewed->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($extended->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($paid->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($newcomer->refresh()->status)->toBe(OrderStatus::Pending);
});

it('requires the previewed order ids to cancel overdue orders (#359)', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    $overdue = followUpOrder($brand, dueOn: '2026-10-01');

    $this->actingAs($admin)->post('http://admin.commerce.test/admin/orders/cancel-overdue')
        ->assertSessionHasErrors('orderIds');

    expect($overdue->refresh()->status)->toBe(OrderStatus::Pending);
});

it('re-checks the overdue day on the locked row, so an extend after selection saves the order (#359)', function (): void {
    commerceOperator();
    $brand = $this->withBrand();
    $order = followUpOrder($brand, dueOn: '2026-10-01');

    $action = app(CancelUnpaidOrder::class);
    $outcome = app(ActionDispatcher::class)->as(Actor::system('commerce:test'))
        ->dispatch(CancelOverdueBankTransferOrders::class, [$brand->id], [$order->id]);
    expect($outcome->cancelledCount())->toBe(1);

    $late = followUpOrder($brand, dueOn: '2026-10-01');
    $stale = Order::withoutBrandScope()->find($late->id);
    $late->forceFill(['settlement_due_on' => '2026-10-30'])->save();

    // The closure is what the bulk loop hands CancelUnpaidOrder: it refuses on the fresh row.
    expect(fn () => $action->handle($stale, null, fn (Order $locked): bool => $locked->settlement_due_on?->toDateString() < '2026-10-11'))
        ->toThrow(RuntimeException::class)
        ->and($late->refresh()->status)->toBe(OrderStatus::Pending);
});

it('cancels only the previewed uncollected on-site orders (#359)', function (): void {
    commerceOperator();
    $brand = $this->withBrand();
    $event = '01J00000000000000000000001';
    $listed = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null, ['event_id' => $event]);
    $unlisted = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null, ['event_id' => $event]);

    $outcome = app(ActionDispatcher::class)->as(Actor::system('commerce:test'))
        ->dispatch(CancelUncollectedOnSiteOrders::class, $event, [$brand->id], [$listed->id]);

    expect($outcome->cancelledCount())->toBe(1)
        ->and($listed->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($unlisted->refresh()->status)->toBe(OrderStatus::Pending);
});

it('does not stop the bulk cancel when one order cannot be cancelled', function (): void {
    commerceOperator();
    $brand = $this->withBrand();
    $first = followUpOrder($brand, dueOn: '2026-10-01');
    $second = followUpOrder($brand, dueOn: '2026-10-02');

    // The first order is one the Action refuses (settled outside this
    // instance): the batch reports it and carries on with the second.
    $first->forceFill(['legacy_source' => 'eventula'])->save();

    $outcome = app(ActionDispatcher::class)->as(Actor::system('commerce:test'))
        ->dispatch(CancelOverdueBankTransferOrders::class, [$brand->id]);

    $byId = collect($outcome->items)->keyBy('orderId');

    expect($outcome->cancelledCount())->toBe(1)
        ->and($outcome->skippedCount())->toBe(1)
        ->and($byId[$first->id]['cancelled'])->toBeFalse()
        ->and($byId[$first->id]['reason'])->not->toBeNull()
        ->and($byId[$second->id]['cancelled'])->toBeTrue()
        ->and($second->refresh()->status)->toBe(OrderStatus::Cancelled);
});

it('cancels the uncollected on-site orders of one event only', function (): void {
    commerceOperator();
    $brand = $this->withBrand();
    $event = '01J00000000000000000000001';
    $otherEvent = '01J00000000000000000000002';
    $uncollected = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null, ['event_id' => $event]);
    $elsewhere = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null, ['event_id' => $otherEvent]);
    $transfer = followUpOrder($brand, SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-01', ['event_id' => $event]);
    $paid = followUpOrder($brand, SettlementAccount::PROVIDER_ON_SITE, null, ['event_id' => $event]);
    $paid->forceFill(['status' => OrderStatus::Paid])->save();

    $outcome = app(ActionDispatcher::class)->as(Actor::system('commerce:test'))->dispatch(CancelUncollectedOnSiteOrders::class, $event, [$brand->id]);

    expect($outcome->cancelledCount())->toBe(1)
        ->and($outcome->items[0]['orderId'])->toBe($uncollected->id)
        ->and($uncollected->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($elsewhere->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($transfer->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($paid->refresh()->status)->toBe(OrderStatus::Paid);
});

it('403s the follow-up actions without the book-manual-payment capability', function (): void {
    [, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders']);
    $brand = $this->withBrand();
    $order = followUpOrder($brand, dueOn: '2026-10-01');

    $this->actingAs($admin)->post(followUpUrl($order, 'remind'))->assertForbidden();
    $this->actingAs($admin)->post(followUpUrl($order, 'extend-deadline'), ['dueOn' => '2026-10-30'])->assertForbidden();
    $this->actingAs($admin)->getJson('http://admin.commerce.test/admin/orders/overdue-bank-transfers')->assertForbidden();
    $this->actingAs($admin)->post('http://admin.commerce.test/admin/orders/cancel-overdue', ['orderIds' => [$order->id]])->assertForbidden();

    commerceAssertDenied(CancelUncollectedOnSiteOrders::class, '01J00000000000000000000001', [$brand->id]);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending)
        ->and(followUpReminders())->toBe(0);
});

it('schedules no reminder and no cancellation of unpaid orders', function (): void {
    $events = collect(app(Schedule::class)->events());

    expect($events)->not->toBeEmpty();

    // Commands, closures and queued jobs alike: whatever names an event (its
    // command line, its description, a job class carried by the callback)
    // must not remind or cancel deferred payments.
    foreach ($events as $event) {
        // F5c's day-before pickup reminder (D-COM-32) reminds a guest of goods
        // they have already paid for; its name and description say "remind"
        // for that reason, and it never touches a deferred payment.
        if (str_contains((string) $event->command, 'commerce:remind-pickups')) {
            continue;
        }

        // The row-seat reminder (0.35.0, #614) asks a row ticket's holders to
        // pick their seat; it reads Resources' claims and never a payment.
        if (str_contains((string) $event->command, 'resources:remind-row-seats')) {
            continue;
        }

        $label = implode(' | ', array_filter([
            (string) $event->command,
            (string) $event->description,
            $event instanceof CallbackEvent ? followUpCallbackLabel($event) : null,
        ]));

        expect($label)->not->toBeEmpty();

        $stripped = str_replace('commerce:cancel-unpaid-reversals', '', $label);

        expect($stripped)->not->toMatch('/remind|cancel[-: _]?overdue|cancel[-: _]?uncollected|cancel[-: _]?unpaid|CancelOverdue|CancelUncollected|CancelUnpaidOrder|RemindDeferred/i');
    }
});

it('refuses with a translated message that carries no order id (#359)', function (): void {
    commerceOperator();
    $brand = $this->withBrand();
    $order = followUpOrder($brand);
    $order->forceFill(['status' => OrderStatus::Paid])->save();

    $message = null;

    try {
        app(CancelUnpaidOrder::class)->handle($order->refresh(), null);
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toBe(__('The order is :status; only a pending order can be cancelled as unpaid.', ['status' => 'paid']))
        ->and($message)->not->toContain($order->id);
});
