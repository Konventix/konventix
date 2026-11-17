<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #360 (P2, P3): the door cash desk, Kasse. Helpers prefixed `pos*` (Pest
 * helpers are process-global).
 */
const POS_EVENT = '01J00000000000000000000001';

function posUrl(string $path = '', string $event = POS_EVENT): string
{
    return "http://admin.commerce.test/admin/events/{$event}/pos{$path}";
}

/** A pending order of the event with a pending on-site payment and one registration line. */
function posOrder(Brand $brand, array $attributes = [], string $name = 'Erika Musterfrau', string $email = 'erika@musterfrau.example'): Order
{
    $order = deferredInvoiceOrder(party: BillingPartyData::ofAccount($name, $email));
    $order->forceFill(['event_id' => POS_EVENT, ...$attributes])->save();
    OrderLine::withoutBrandScope()->where('order_id', $order->id)->update([
        'settles_kind' => 'registration',
        'settles_ref' => (string) Str::ulid(),
    ]);
    deferredPendingPayment($order, SettlementAccount::PROVIDER_ON_SITE);

    return $order->refresh();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-11 10:00:00');
    Storage::fake('invoices');
});

it('lists on-site pending and reversed orders of this event only, within the console brands', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $pending = posOrder($brand);
    $reversed = posOrder($brand);
    $reversed->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    Payment::withoutBrandScope()->where('order_id', $reversed->id)->update(['status' => PaymentStatus::Failed->value]);
    $elsewhere = posOrder($brand, ['event_id' => '01J00000000000000000000002']);
    $paid = posOrder($brand);
    $paid->forceFill(['status' => OrderStatus::Paid])->save();
    $transferOnly = posOrder($brand);
    Payment::withoutBrandScope()->where('order_id', $transferOnly->id)->update(['provider' => SettlementAccount::PROVIDER_BANK_TRANSFER]);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $strangers = posOrder($foreign);
    $strangers->forceFill(['brand_id' => $foreign->id])->save();

    $this->actingAs($cashier)->get(posUrl())->assertOk()->assertInertia(fn ($page) => $page
        ->component('admin/pos/Index')
        ->where('orders', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$pending->id, $reversed->id])->sort()->values()->all())
        ->where('canCancelUncollected', true));

    expect([$elsewhere->id, $paid->id, $transferOnly->id, $strangers->id])->each->toBeString();
});

it('forbids an account that only checks people in, and offers it no page (ADR-0018)', function (): void {
    [, $scanner] = commerceOperator(['platform.access-admin', 'admission.check-in-attendees']);
    $brand = $this->withBrand();
    $order = posOrder($brand);

    $this->actingAs($scanner)->get(posUrl())->assertForbidden();
    $this->actingAs($scanner)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'cash'])->assertForbidden();
    $this->actingAs($scanner)->getJson(posUrl("/orders/{$order->id}/status"))->assertForbidden();
    $this->actingAs($scanner)->getJson(posUrl('/uncollected'))->assertForbidden();
    $this->actingAs($scanner)->post(posUrl('/cancel-uncollected'), ['orderIds' => [$order->id]])->assertForbidden();

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('finds an order by the username of its payer account', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $payer = User::factory()->create(['username' => 'kassenkind']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $payer->getKey()]);
    $kid = posOrder($brand, ['payer_user_id' => $payer->getKey()]);
    posOrder($brand, [], 'Bert Muster', 'bert@muster.example');

    $ids = fn (string $term): array => collect(
        $this->actingAs($cashier)->get(posUrl('?search='.urlencode($term)))->viewData('page')['props']['orders'],
    )->pluck('id')->all();

    expect($ids('kassenkind'))->toBe([$kid->id])
        ->and($ids('@kassenkind'))->toBe([$kid->id]);

    // #788: the desk shows what it matched on.
    $rows = collect($this->actingAs($cashier)->get(posUrl('?search=kassenkind'))->viewData('page')['props']['orders']);

    expect($rows->first()['buyerUsername'])->toBe('kassenkind');
});

it('finds an order by buyer name, email, order reference and registration number', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $anna = posOrder($brand, [], 'Anna Beispiel', 'anna@beispiel.example');
    $bert = posOrder($brand, [], 'Bert Muster', 'bert@muster.example');
    $registration = OrderLine::withoutBrandScope()->where('order_id', $bert->id)->value('settles_ref');

    $ids = fn (string $term): array => collect(
        $this->actingAs($cashier)->get(posUrl('?search='.urlencode($term)))->viewData('page')['props']['orders'],
    )->pluck('id')->all();

    expect($ids('Anna Bei'))->toBe([$anna->id])
        ->and($ids('bert@muster'))->toBe([$bert->id])
        ->and($ids(strtolower(substr($anna->id, -8))))->toBe([$anna->id])
        ->and($ids(strtoupper(substr($registration, -8))))->toBe([$bert->id])
        ->and($ids('nobody-at-all'))->toBe([]);
});

it('books Bar as cash and settles the order through BookPayment', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'cash', 'reference' => 'ABCD1234'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $payment = Payment::withoutBrandScope()->where('order_id', $order->id)->where('status', PaymentStatus::Succeeded->value)->sole();
    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->method)->toBe(PaymentMethod::Cash)
        ->and($payment->reference)->toBeNull()
        ->and($payment->booked_by_user_id)->toBe($cashier->id)
        ->and($payment->received_at->toIso8601String())->toBe(now()->toIso8601String());
});

it('books Karte with the SumUp transaction number as reference and refuses a malformed one', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'card_terminal', 'reference' => 'a b'])
        ->assertSessionHasErrors('reference');
    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'bank_transfer'])
        ->assertSessionHasErrors('method');
    expect($order->refresh()->status)->toBe(OrderStatus::Pending);

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'card_terminal', 'reference' => 'TX12ab34'])
        ->assertSessionHasNoErrors();

    $payment = Payment::withoutBrandScope()->where('order_id', $order->id)->where('status', PaymentStatus::Succeeded->value)->sole();
    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->method)->toBe(PaymentMethod::CardTerminal)
        ->and($payment->reference)->toBe('TX12ab34');
});

it('does not book an order of another event or another brand', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book", '01J00000000000000000000009'), ['method' => 'cash'])->assertNotFound();

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('answers the poll with pending until Admission issued the ticket, then with its reference', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);
    $registration = OrderLine::withoutBrandScope()->where('order_id', $order->id)->value('settles_ref');

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'cash']);

    $this->actingAs($cashier)->getJson(posUrl("/orders/{$order->id}/status"))
        ->assertOk()->assertJson(['paid' => true, 'ready' => false, 'tickets' => [], 'expected' => 1]);

    event(new AdmissionIssued(
        admissionId: (string) Str::ulid(),
        registrationId: $registration,
        eventId: POS_EVENT,
        brandId: $brand->id,
        role: 'participant',
        holderUserId: null,
        issuedAt: now()->toIso8601String(),
        ticketReference: 'AB12-CD34',
    ));

    $this->actingAs($cashier)->getJson(posUrl("/orders/{$order->id}/status"))
        ->assertOk()->assertJson(['ready' => true, 'tickets' => [['reference' => 'AB12-CD34']]]);
});

it('previews the uncollected on-site orders and cancels the confirmed ones', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $listed = posOrder($brand);
    $other = posOrder($brand, ['event_id' => '01J00000000000000000000002']);
    $reversed = posOrder($brand);
    $reversed->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    $this->actingAs($cashier)->getJson(posUrl('/uncollected'))->assertOk()
        ->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.id', $listed->id);

    $this->actingAs($cashier)->post(posUrl('/cancel-uncollected'), ['orderIds' => [$listed->id, $other->id]])->assertRedirect();

    expect($listed->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($other->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($reversed->refresh()->status)->toBe(OrderStatus::PaymentReversed);

    $this->actingAs($cashier)->post(posUrl('/cancel-uncollected'), [])->assertSessionHasErrors('orderIds');
});

it('refuses to take cash for an order cancelled between the list and the booking', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);
    $order->forceFill(['status' => OrderStatus::Cancelled])->save();
    Event::fake([PaymentUnapplied::class]);

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'cash'])
        ->assertInvalid(['order' => 'cancelled in the meantime']);

    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->where('status', PaymentStatus::Succeeded->value)->exists())->toBeFalse()
        ->and($order->refresh()->status)->toBe(OrderStatus::Cancelled);
    Event::assertNotDispatched(PaymentUnapplied::class);
});

it('refuses a second booking of an order that is already paid, with a form error and not a 404', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'cash'])->assertSessionHasNoErrors();
    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'cash'])
        ->assertInvalid(['order' => 'already paid']);

    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->where('status', PaymentStatus::Succeeded->value)->count())->toBe(1);
});

it('books a payment_reversed order, which the list shows', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    Payment::withoutBrandScope()->where('order_id', $order->id)->update(['status' => PaymentStatus::Failed->value]);

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'card_terminal', 'reference' => 'TX12ab34'])
        ->assertSessionHasNoErrors();

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->where('status', PaymentStatus::Succeeded->value)->sole()->method)->toBe(PaymentMethod::CardTerminal);
});

it("neither lists nor books an order of another brand's event for a brand A operator", function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $strangers = posOrder($brand);
    $strangers->forceFill(['brand_id' => $foreign->id, 'event_id' => '01J00000000000000000000003'])->save();

    $this->actingAs($cashier)->get(posUrl('', '01J00000000000000000000003'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('orders', []));
    $this->actingAs($cashier)->post(posUrl("/orders/{$strangers->id}/book", '01J00000000000000000000003'), ['method' => 'cash'])->assertNotFound();
    $this->actingAs($cashier)->getJson(posUrl("/orders/{$strangers->id}/status", '01J00000000000000000000003'))->assertNotFound();

    expect($strangers->refresh()->status)->toBe(OrderStatus::Pending);
});

it('shows every ticket of every registration of the order in the poll', function (): void {
    [, $cashier] = commerceOperator();
    $brand = $this->withBrand();
    $order = posOrder($brand);
    $first = OrderLine::withoutBrandScope()->where('order_id', $order->id)->value('settles_ref');
    $second = (string) Str::ulid();
    OrderLine::withoutBrandScope()->where('order_id', $order->id)->first()->replicate()->forceFill(['id' => (string) Str::ulid(), 'position' => 99, 'settles_ref' => $second])->save();

    $this->actingAs($cashier)->post(posUrl("/orders/{$order->id}/book"), ['method' => 'cash']);

    $issue = fn (string $registration, string $reference) => event(new AdmissionIssued(
        admissionId: (string) Str::ulid(),
        registrationId: $registration,
        eventId: POS_EVENT,
        brandId: $brand->id,
        role: 'participant',
        holderUserId: null,
        issuedAt: now()->toIso8601String(),
        ticketReference: $reference,
    ));

    $issue($first, 'AA11-AA11');
    $this->actingAs($cashier)->getJson(posUrl("/orders/{$order->id}/status"))
        ->assertJson(['ready' => false, 'expected' => 2, 'tickets' => [['reference' => 'AA11-AA11']]]);

    $issue($first, 'AA22-AA22');
    $issue($second, 'BB11-BB11');
    $this->actingAs($cashier)->getJson(posUrl("/orders/{$order->id}/status"))
        ->assertJson(['ready' => true])
        ->assertJsonCount(3, 'tickets');
});
