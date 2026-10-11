<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #359: `/admin/orders?view=awaiting-settlement` — orders with a pending
 * payment on a deferred provider, overdue first, with the days past the due
 * day counted in the brand's own calendar.
 */
function awaitingRows($response): Collection
{
    return collect($response->viewData('page')['props']['orders']['data']);
}

function awaitingOrder(string $provider, ?string $dueOn, array $attributes = []): Order
{
    $order = Order::factory()->create([
        'status' => OrderStatus::Pending,
        'settlement_due_on' => $dueOn,
        ...$attributes,
    ]);
    deferredPendingPayment($order, $provider);

    return $order;
}

it('lists only orders with a pending deferred payment, overdue first, undated last', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    Carbon::setTestNow('2026-10-11 10:00:00');

    $later = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-20');
    $overdue = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-01');
    $undated = awaitingOrder(SettlementAccount::PROVIDER_ON_SITE, null);
    $today = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-11');

    $paid = Order::factory()->create(['status' => OrderStatus::Paid, 'settlement_due_on' => '2026-09-01']);
    Payment::factory()->succeeded()->create(['order_id' => $paid->id, 'provider' => SettlementAccount::PROVIDER_BANK_TRANSFER]);
    $hosted = Order::factory()->create(['status' => OrderStatus::Pending]);
    Payment::factory()->create(['order_id' => $hosted->id, 'provider' => 'stripe', 'status' => PaymentStatus::Pending]);
    $expired = Order::factory()->create(['status' => OrderStatus::Cancelled]);
    Payment::factory()->create(['order_id' => $expired->id, 'provider' => SettlementAccount::PROVIDER_BANK_TRANSFER, 'status' => PaymentStatus::Expired]);

    $response = $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders?view=awaiting-settlement')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/orders/Index')
            ->where('filters.view', 'awaiting-settlement')
            ->has('orders.data', 4));

    expect(awaitingRows($response)->pluck('id')->all())->toBe([$overdue->id, $today->id, $later->id, $undated->id]);
    expect(awaitingRows($response)->first())->toMatchArray([
        'pendingProvider' => 'bank_transfer',
        'settlementDueOn' => '2026-10-01',
        'daysOverdue' => 10,
    ]);
});

it('narrows to one provider and ignores a provider that is not deferred', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();

    $transfer = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-01');
    $door = awaitingOrder(SettlementAccount::PROVIDER_ON_SITE, '2026-10-02');

    $ids = fn (string $query) => awaitingRows($this->actingAs($admin)
        ->get("http://admin.commerce.test/admin/orders?view=awaiting-settlement{$query}")
        ->assertOk())->pluck('id')->all();

    expect($ids('&provider=on_site'))->toBe([$door->id])
        ->and($ids('&provider=bank_transfer'))->toBe([$transfer->id])
        ->and($ids('&provider=stripe'))->toBe([$transfer->id, $door->id]);
});

it('narrows to one event with ?event= and keeps it in the echoed filters (#359)', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();

    $here = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-01', ['event_id' => '01J00000000000000000000001']);
    $hereToo = awaitingOrder(SettlementAccount::PROVIDER_ON_SITE, '2026-10-02', ['event_id' => '01J00000000000000000000001']);
    awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-03', ['event_id' => '01J00000000000000000000002']);
    awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-04', ['event_id' => null]);

    $response = $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders?view=awaiting-settlement&event=01J00000000000000000000001')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters.event', '01J00000000000000000000001'));

    expect(awaitingRows($response)->pluck('id')->all())->toBe([$here->id, $hereToo->id]);
});

it('shows the provider of the pending deferred row, not of the latest attempt', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();

    $order = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-20');
    Payment::factory()->failed()->create(['order_id' => $order->id, 'provider' => 'mollie']);

    $row = awaitingRows($this->actingAs($admin)->get('http://admin.commerce.test/admin/orders?view=awaiting-settlement'))->first();

    expect($row['pendingProvider'])->toBe('bank_transfer')
        ->and($row['reference'])->toBe(strtoupper(substr($order->id, -8)));
});

it('counts the days overdue in the brand\'s own calendar, 0 when not overdue', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Pacific/Auckland',
    ));

    // 2026-10-11 20:00 UTC is already 2026-10-12 in Auckland (NZDT).
    Carbon::setTestNow('2026-10-11 20:00:00');
    $overdue = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-11');
    $dueToday = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-12');

    $rows = awaitingRows($this->actingAs($admin)->get('http://admin.commerce.test/admin/orders?view=awaiting-settlement'))->keyBy('id');

    expect($rows[$overdue->id]['daysOverdue'])->toBe(1)
        ->and($rows[$overdue->id]['brandToday'])->toBe('2026-10-12')
        ->and($rows[$dueToday->id]['daysOverdue'])->toBe(0);
});

it('never lists the orders of another operator\'s brand', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $mine = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-01');

    $this->withBrand(Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]));
    awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-09-01');

    $rows = awaitingRows($this->actingAs($admin)->get('http://admin.commerce.test/admin/orders?view=awaiting-settlement')->assertOk());

    expect($rows->pluck('id')->all())->toBe([$mine->id]);
});

it('403s the view without the view-orders capability and leaves the normal list unchanged', function (): void {
    [, $denied] = commerceOperator(['platform.access-admin']);

    $this->actingAs($denied)
        ->get('http://admin.commerce.test/admin/orders?view=awaiting-settlement')
        ->assertForbidden();
});

it('keeps the ordinary list free of awaiting-settlement figures', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2020-01-01');

    $row = awaitingRows($this->actingAs($admin)->get('http://admin.commerce.test/admin/orders?provider=on_site'))->firstWhere('id', $order->id);

    expect($row['pendingProvider'])->toBeNull()
        ->and($row['daysOverdue'])->toBe(0);
});

it('never lists a stale pending row on a cancelled or paid order, but keeps a payment-reversed one (#359)', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();

    $open = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-20');
    $reversed = awaitingOrder(SettlementAccount::PROVIDER_ON_SITE, null, ['status' => OrderStatus::PaymentReversed]);
    $cancelled = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-01', ['status' => OrderStatus::Cancelled]);
    $paid = awaitingOrder(SettlementAccount::PROVIDER_BANK_TRANSFER, '2026-10-01', ['status' => OrderStatus::Paid]);

    $ids = awaitingRows($this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders?view=awaiting-settlement')
        ->assertOk())->pluck('id');

    expect($ids->all())->toContain($open->id, $reversed->id)
        ->and($ids->all())->not->toContain($cancelled->id)
        ->and($ids->all())->not->toContain($paid->id);
});
