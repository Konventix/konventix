<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Konventix\Commerce\Actions\ReturnOrderStock;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #744: the writes on an order and the settings writes through the token API.
 * Booking counts the order's gross against the token's money limit (#743).
 * Helper names prefixed `comAct`.
 *
 * @param  list<string>  $permissions
 * @param  array<string, mixed>  $token
 * @return array{secret: string, brand: Brand, other: Brand, token: ApiToken, operator: Operator}
 */
function comActWorld(array $permissions = ['commerce.book-manual-payment', 'commerce.view-orders', 'commerce.issue-refunds', 'commerce.issue-invoices', 'commerce.manage-brand-settings', 'commerce.manage-waiting-room', 'commerce.export-bookkeeping'], array $token = []): array
{
    [$operator, $apiToken, $secret] = apiTokenFor($permissions, $token);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    app(BrandContext::class)->set($brand);

    return ['secret' => $secret, 'brand' => $brand, 'other' => $other, 'token' => $apiToken, 'operator' => $operator];
}

function comActBody(Order $order, array $overrides = []): array
{
    return ['method' => 'bank_transfer', 'amount' => (string) $order->total_gross, 'receivedOn' => now()->toDateString(), 'reference' => 'RE-1', ...$overrides];
}

function comActAudit(string $action): object
{
    return DB::table('audit_log_entries')->where('action', $action)->sole();
}

it('books a payment within the token\'s money limit, writes the ledger and audits the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = comActWorld(token: ['money_limit_cents' => 20000]);
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    $order->forceFill(['total_gross' => '119.00'])->save();

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:book-payment"), comActBody($order), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.id', $order->id);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid);
    $row = ApiTokenMoneyMovement::query()->where('api_token_id', $token->getKey())->sole();
    expect($row->amount_cents)->toBe(11900)->and($row->status)->toBe('confirmed')->and($row->subject_ref)->toBe($order->id);
    $entry = comActAudit('commerce.order.payment-booked');
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey())->and($entry->subject_id)->toBe($order->id);
    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->sole()->booked_by_user_id)->toBe($token->issued_by_user_id);
});

it('refuses to book at limit 0 and over the limit, moving nothing', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = comActWorld();
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    $order->forceFill(['total_gross' => '119.00'])->save();

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:book-payment"), comActBody($order), apiHeaders($secret))
        ->assertForbidden()->assertJsonPath('code', 'money_limit_exceeded')->assertJsonPath('moneyLimit.requestedCents', 11900)->assertJsonPath('moneyLimit.limitCents', 0);
    expect($order->refresh()->status)->toBe(OrderStatus::Pending)
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'extensibility.api-token.money-limit-exceeded')->count())->toBe(1);

    $token->forceFill(['money_limit_cents' => 11899])->save();
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:book-payment"), comActBody($order, ['reference' => 'RE-2']), apiHeaders($secret))->assertForbidden()->assertJsonPath('code', 'money_limit_exceeded');
    expect($order->refresh()->status)->toBe(OrderStatus::Pending)->and(Payment::withoutBrandScope()->where('order_id', $order->id)->where('status', 'succeeded')->count())->toBe(0);
});

it('gives the room back when the booking is refused by the Action, and does not charge a refused amount', function (): void {
    ['secret' => $secret, 'brand' => $brand] = comActWorld(token: ['money_limit_cents' => 50000]);
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:book-payment"), comActBody($order, ['amount' => '1.00']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['amount']);
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:book-payment"), comActBody($order, ['receivedOn' => now()->addDays(2)->toDateString()]), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['receivedOn']);
    expect(ApiTokenMoneyMovement::query()->count())->toBe(0);

    // Paid already: refused before it takes any room.
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:book-payment"), comActBody($order), apiHeaders($secret))->assertOk();
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:book-payment"), comActBody($order), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['order']);
    expect(ApiTokenMoneyMovement::query()->count())->toBe(1);
});

it('refuses the order writes without the capability, and finds no order of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comActWorld(token: ['money_limit_cents' => 50000]);
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    app(BrandContext::class)->set($other);
    $foreign = commerceAwaitingBankTransferOrder($other, now()->addDays(3)->toDateString());
    app(BrandContext::class)->set($brand);

    [, , $none] = apiTokenFor(['commerce.view-orders']);
    foreach (['book-payment' => [], 'cancel-unpaid' => [], 'remind' => [], 'extend-deadline' => ['dueOn' => now()->addDays(9)->toDateString()], 'return-stock' => ['handedOut' => true]] as $what => $body) {
        $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:{$what}"), $body, apiHeaders($none))->assertForbidden();
        $this->postJson(apiUrl("brands/sxlan/orders/{$foreign->id}:{$what}"), $what === 'book-payment' ? comActBody($foreign) : $body, apiHeaders($secret))->assertNotFound();
    }
    $this->putJson(apiUrl("brands/sxlan/orders/{$order->id}/billing-address"), [], apiHeaders($none))->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/orders/{$foreign->id}/billing-address"), [], apiHeaders($secret))->assertNotFound();
    expect($foreign->refresh()->status)->toBe(OrderStatus::Pending);
});

it('cancels an unpaid transfer order without touching the money limit', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = comActWorld();
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());

    // A paid order is refused (422); an unpaid one is cancelled although the limit is 0.
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:cancel-unpaid"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)->and(ApiTokenMoneyMovement::query()->count())->toBe(0);
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:cancel-unpaid"), [], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['order']);
    $cancelled = DB::table('audit_log_entries')->where('action', 'authorization.denied')->count();
    expect($cancelled)->toBe(0)->and($token->money_limit_cents)->toBe(0);

    // #744: cancelling voids the receivable, releases coupons and lapses registrations: once, naming the token.
    $entry = comActAudit('commerce.order.cancelled-unpaid');
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey())->and($entry->subject_id)->toBe($order->id);
});

it('leaves no audit entry for a cancel-unpaid that is refused or only tried in a dry run', function (): void {
    ['secret' => $secret, 'brand' => $brand] = comActWorld();
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:cancel-unpaid?dryRun=true"), [], apiHeaders($secret))->assertStatus(400);
    $order->forceFill(['status' => OrderStatus::Paid])->save();
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:cancel-unpaid"), [], apiHeaders($secret))->assertStatus(422);

    expect(DB::table('audit_log_entries')->where('action', 'commerce.order.cancelled-unpaid')->count())->toBe(0);
});

/**
 * #744 defect 4: every write on an order that a token can reach leaves an entry
 * that names the token. Each of the other verbs has its own test above; this one
 * is the sweep that fails when a new verb is added without one.
 */
it('leaves an audit entry naming the token for every order write a token can reach', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = comActWorld(token: ['money_limit_cents' => 100000]);
    Queue::fake([SendQueuedMessage::class]);
    $named = fn (string $action): bool => DB::table('audit_log_entries')->where('action', $action)->where('actor_type', 'api_token')->where('actor_id', (string) $token->getKey())->exists();

    // :book-payment
    $booked = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    $booked->forceFill(['total_gross' => '119.00'])->save();
    $this->postJson(apiUrl("brands/sxlan/orders/{$booked->id}:book-payment"), comActBody($booked), apiHeaders($secret))->assertOk();

    // :cancel-unpaid
    $unpaid = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    $this->postJson(apiUrl("brands/sxlan/orders/{$unpaid->id}:cancel-unpaid"), [], apiHeaders($secret))->assertOk();

    // :extend-deadline
    $extend = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    $this->postJson(apiUrl("brands/sxlan/orders/{$extend->id}:extend-deadline"), ['dueOn' => now()->addDays(9)->toDateString()], apiHeaders($secret))->assertOk();

    // :remind
    $remind = deferredInvoiceOrder('119.00', orderMailsRecipient($brand->id));
    $remind->forceFill(['settlement_due_on' => now()->addDays(3)->toDateString()])->save();
    deferredPendingPayment($remind, SettlementAccount::PROVIDER_BANK_TRANSFER, SettlementAccount::factory()->bankTransfer()->create(['brand_id' => $brand->id]));
    $this->postJson(apiUrl("brands/sxlan/orders/{$remind->id}:remind"), [], apiHeaders($secret))->assertOk();

    // billing-address
    $billing = deferredInvoiceOrder('119.00');
    $this->putJson(apiUrl("brands/sxlan/orders/{$billing->id}/billing-address"), ['recipientName' => 'Erika Musterfrau', 'organizationName' => null, 'addressLine' => 'Hauptstr. 1', 'postalCode' => '34117', 'city' => 'Kassel', 'countryCode' => 'DE', 'vatId' => null], apiHeaders($secret))->assertOk();

    // :return-stock
    $stock = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    $stock->forceFill(['status' => OrderStatus::Cancelled, 'stock_note' => 'Two shirts left'])->save();
    $this->postJson(apiUrl("brands/sxlan/orders/{$stock->id}:return-stock"), ['handedOut' => true], apiHeaders($secret))->assertOk();

    foreach (['commerce.order.payment-booked', 'commerce.order.cancelled-unpaid', 'commerce.order.settlement-deadline-extended', 'commerce.order.payment-reminded', 'commerce.order.billing-address-added', ReturnOrderStock::AUDIT_HANDLED] as $action) {
        expect($named($action))->toBeTrue("no audit entry '{$action}' names the token");
    }

    // :refund and the coupon give-back are proven where their fixtures live: OrderRefundApiTest ('commerce.order.refunded')
    // and CommerceApiTest ('commerce.coupon.use-given-back').
});

it('mails a reminder once a day, audited with the token, and refuses a second one', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = comActWorld();
    Queue::fake([SendQueuedMessage::class]);
    $payer = orderMailsRecipient($brand->id);
    $order = deferredInvoiceOrder('119.00', $payer);
    $order->forceFill(['settlement_due_on' => now()->addDays(3)->toDateString()])->save();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, SettlementAccount::factory()->bankTransfer()->create(['brand_id' => $brand->id]));

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:remind?dryRun=true"), [], apiHeaders($secret))->assertStatus(400)->assertJsonPath('code', 'dry_run_unsupported');
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:remind"), [], apiHeaders($secret))->assertOk();
    expect($order->refresh()->settlement_reminded_at)->not->toBeNull();
    $entry = comActAudit('commerce.order.payment-reminded');
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey());
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:remind"), [], apiHeaders($secret))->assertStatus(422);
});

it('extends the transfer deadline, dry run keeps the old day, audited with the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = comActWorld();
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    $new = now()->addDays(10)->toDateString();
    $url = apiUrl("brands/sxlan/orders/{$order->id}:extend-deadline");

    $this->postJson($url.'?dryRun=true', ['dueOn' => $new], apiHeaders($secret))->assertOk()->assertJsonPath('data.settlementDueOn', $new);
    expect($order->refresh()->settlement_due_on->toDateString())->toBe(now()->addDays(3)->toDateString())
        ->and(DB::table('audit_log_entries')->where('action', 'commerce.order.settlement-deadline-extended')->count())->toBe(0);
    $this->postJson($url, ['dueOn' => $new], apiHeaders($secret))->assertOk();
    expect($order->refresh()->settlement_due_on->toDateString())->toBe($new)
        ->and(comActAudit('commerce.order.settlement-deadline-extended')->actor_id)->toBe((string) $token->getKey());
    $this->postJson($url, ['dueOn' => now()->subDays(2)->toDateString()], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['dueOn']);
    $this->postJson($url, ['dueOn' => 'soon'], apiHeaders($secret))->assertStatus(422);
});

it('refuses return-stock for an order with no stock waiting', function (): void {
    ['secret' => $secret, 'brand' => $brand] = comActWorld();
    $order = commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:return-stock"), ['handedOut' => true], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['order']);
});

it('adds the billing address to an order and audits it', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = comActWorld();
    $order = deferredInvoiceOrder('119.00');
    $body = ['recipientName' => 'Erika Musterfrau', 'organizationName' => null, 'addressLine' => 'Hauptstr. 1', 'postalCode' => '34117', 'city' => 'Kassel', 'countryCode' => 'DE', 'vatId' => null];

    $this->putJson(apiUrl("brands/sxlan/orders/{$order->id}/billing-address"), [...$body, 'city' => null], apiHeaders($secret))->assertStatus(422);
    $this->putJson(apiUrl("brands/sxlan/orders/{$order->id}/billing-address"), $body, apiHeaders($secret))->assertOk()->assertJsonPath('data.id', $order->id);
    expect($order->refresh()->billing_party->city)->toBe('Kassel')
        ->and(comActAudit('commerce.order.billing-address-added')->actor_id)->toBe((string) $token->getKey());
});

it('changes the brand settings, waiting room and bookkeeping settings, each audited with the token', function (): void {
    ['secret' => $secret, 'token' => $token, 'operator' => $operator] = comActWorld();
    BookkeepingSettings::factory()->create(['operator_id' => $operator->getKey()]);

    $this->putJson(apiUrl('brands/sxlan/commerce-settings'), ['reversalRepaymentDays' => 14], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.reversalRepaymentDays', 14);
    $this->putJson(apiUrl('brands/sxlan/commerce-settings'), ['reversalRepaymentDays' => 0], apiHeaders($secret))->assertStatus(422);
    $this->putJson(apiUrl('brands/sxlan/waiting-room-settings'), ['admitPerInterval' => 20, 'admissionTtlMinutes' => 15], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.admitPerInterval', 20);
    $this->putJson(apiUrl('bookkeeping/settings'), [
        'consultantNumber' => 1234, 'clientNumber' => 99, 'glAccountLength' => 5, 'debtorAccount' => '10001',
        'revenueStandard' => '8401', 'revenueReduced' => '8301', 'revenueReverseCharge' => '8337', 'revenueSmallBusiness' => '8196',
    ], apiHeaders($secret))->assertOk()->assertJsonPath('data.consultantNumber', 1234)->assertJsonPath('data.glAccountLength', 5);
    $this->putJson(apiUrl('bookkeeping/settings'), ['glAccountLength' => 1], apiHeaders($secret))->assertStatus(422);

    foreach (['commerce.brand-settings.saved', 'commerce.waiting-room.settings-saved', 'commerce.bookkeeping.settings-saved'] as $action) {
        expect(comActAudit($action)->actor_id)->toBe((string) $token->getKey());
    }

    [, , $none] = apiTokenFor(['commerce.view-orders']);
    $this->putJson(apiUrl('brands/sxlan/commerce-settings'), ['reversalRepaymentDays' => 3], apiHeaders($none))->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/waiting-room-settings'), ['admitPerInterval' => 2, 'admissionTtlMinutes' => 5], apiHeaders($none))->assertForbidden();
    $this->putJson(apiUrl('bookkeeping/settings'), [], apiHeaders($none))->assertForbidden();
});
