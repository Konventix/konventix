<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\DrawCreditNoteNumber;
use Konventix\Commerce\Actions\DrawInvoiceNumber;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\ExpireRegistrationOrders;
use Konventix\Commerce\Actions\HandUnpaidReversalToDunning;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Actions\IssueInvoiceAtPlacement;
use Konventix\Commerce\Actions\MarkInvoicePaid;
use Konventix\Commerce\Actions\PlaceOrderFromSettlementRequest;
use Konventix\Commerce\Actions\PlaceRegistrationLineInCart;
use Konventix\Commerce\Actions\PurgeAbandonedCheckouts;
use Konventix\Commerce\Actions\RaiseDunningLevel;
use Konventix\Commerce\Actions\ReclassifyAbandonedOrders;
use Konventix\Commerce\Actions\RecordOwnRefund;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Actions\RecordRefund;
use Konventix\Commerce\Actions\ResolveRemovedCartLines;
use Konventix\Commerce\Actions\SendCreditNoteMail;
use Konventix\Commerce\Actions\SendInvoiceMail;
use Konventix\Commerce\Actions\SendSettlementInstructions;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission as CommercePermission;
use Konventix\Commerce\Enums\ReversalKind;
use Konventix\Commerce\Enums\ReversalStatus;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\CreditNoteNumberRange;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\InvoiceNumberRange;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Refunds\ResolveCreditNoteLines;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Registration\Events\RegistrationSettlementRequested;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for Commerce's system paths and inner Actions (spec §3.3, §3.4):
 * the sweeps, listeners and jobs reach their Actions as named system actors;
 * the Actions that only run inside other Actions are gated like the operation
 * they belong to. One denial and one allow per Action, then the wiring.
 * Helper names prefixed `systemPaths`: Pest helpers are process-global.
 */

/**
 * A console user holding the given Commerce capabilities on `$brand`'s
 * operator, signed in. With `$resolve` the console scope is resolved as the
 * console middleware would; without it the person holds the capability but
 * no request resolved a scope.
 */
function systemPathsAdmin(Brand $brand, array $grants, bool $resolve = true): User
{
    $operator = Operator::query()->findOrFail($brand->operator_id);
    $names = ['platform.access-admin', ...array_map(static fn (CommercePermission $case): string => $case->value, $grants)];

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($names as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'System Paths Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($names);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->forgetCachedPermissions();
    test()->actingAs($admin->fresh());

    if ($resolve) {
        app(ConsoleScope::class)->resolve($operator, $admin);
    }

    return $admin;
}

function systemPathsDispatcher(): ActionDispatcher
{
    return app(ActionDispatcher::class)->as(Actor::system('commerce:test'));
}

/** A paid order with one line and a billing party, brand from the ambient context. */
function systemPathsOrder(array $attributes = []): Order
{
    $order = Order::factory()->paid()->create([
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => '119.00',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
        ...$attributes,
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'label' => 'Rush Shirt',
        'unit_amount_net' => '100.00',
        'tax_rate' => '19.00',
        'line_net' => '100.00',
        'line_tax' => '19.00',
        'line_gross' => '119.00',
    ]);

    return $order->fresh();
}

function systemPathsSnapshot(): PaymentSnapshotData
{
    return new PaymentSnapshotData(paidAt: now()->toIso8601String(), provider: 'stripe', paymentReference: 'pi_paths_1');
}

/** @return array{0: Order, 1: PaymentReversal} */
function systemPathsReversedOrder(): array
{
    $order = systemPathsOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'amount' => (string) $order->total_gross,
        'currency' => $order->currency,
    ]);

    $reversal = PaymentReversal::factory()->create([
        'payment_id' => $payment->id,
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'provider_reference' => 'chb_'.Str::random(10),
        'kind' => ReversalKind::Return,
        'status' => ReversalStatus::Final,
        'amount' => (string) $order->total_gross,
        'currency' => $order->currency,
        'occurred_at' => now()->subDays(8),
        'finalized_at' => now()->subDays(8),
        'repay_due_on' => now()->subDay()->startOfDay(),
    ]);

    return [$order, $reversal];
}

/** @return array<string, mixed> the named arguments of a settlement request for one paid line */
function systemPathsSettlementRequest(Brand $brand, string $settlement = 'instant'): array
{
    $registrationId = (string) Str::ulid();

    return [
        'registrationId' => $registrationId,
        'brandId' => (string) $brand->getKey(),
        'settlement' => $settlement,
        'billingParty' => [
            'organization_name' => null,
            'recipient_name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'address_line' => null,
            'postal_code' => null,
            'city' => null,
            'country_code' => 'DE',
            'vat_id' => null,
        ],
        'lines' => [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
        'priceDisplay' => 'gross',
        'termsDays' => 14,
        'requestKey' => $registrationId,
    ];
}

// ---------------------------------------------------------------------------
// Denials: one per Action, audited, nothing written
// ---------------------------------------------------------------------------

it('refuses the three sweeps to a person without their capability, audited', function (): void {
    $this->withBrand();

    commerceAssertDenied(ExpireCarts::class);
    commerceAssertDenied(ExpireRegistrationOrders::class);
    commerceAssertDenied(RaiseDunningLevel::class);
});

it('refuses the purge and the reclassification of abandoned checkouts to a person, audited (D-CHK-06, D-CHK-07)', function (): void {
    $this->withBrand();

    commerceAssertDenied(PurgeAbandonedCheckouts::class);
    commerceAssertDenied(ReclassifyAbandonedOrders::class);
});

it('refuses the two number draws without IssueInvoices / IssueCreditNotes, audited', function (): void {
    $brand = $this->withBrand();

    commerceAssertDenied(DrawInvoiceNumber::class, (string) $brand->getKey());
    commerceAssertDenied(DrawCreditNoteNumber::class, (string) $brand->getKey());

    expect(InvoiceNumberRange::withoutBrandScope()->count())->toBe(0)
        ->and(CreditNoteNumberRange::withoutBrandScope()->count())->toBe(0);
});

it('refuses IssueInvoice, IssueInvoiceAtPlacement and MarkInvoicePaid without IssueInvoices, audited', function (): void {
    $brand = paidInvoiceBrand();
    $order = systemPathsOrder();
    $invoice = Invoice::factory()->forOrder($order)->create();
    $seller = app(OperatorSettings::class)->sellerForBrand((string) $brand->getKey());

    commerceAssertDenied(IssueInvoice::class, $order, $order->billing_party, $seller, 0);
    commerceAssertDenied(IssueInvoiceAtPlacement::class, $order);
    commerceAssertDenied(MarkInvoicePaid::class, $invoice, systemPathsSnapshot());

    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and($invoice->fresh()->isPaid())->toBeFalse();
});

it('refuses IssueCreditNote without IssueCreditNotes, audited', function (): void {
    $this->withBrand();
    $order = systemPathsOrder();
    Invoice::factory()->forOrder($order)->create();

    commerceAssertDenied(IssueCreditNote::class, $order, IssueCreditNote::REASON_REFUND);

    expect(CreditNote::query()->count())->toBe(0);
});

it('refuses RecordRefund and RecordOwnRefund without IssueRefunds, audited', function (): void {
    $this->withBrand();
    $order = systemPathsOrder();
    $payment = Payment::factory()->succeeded()->create(['order_id' => $order->id, 'amount' => '119.00', 'currency' => 'EUR']);

    commerceAssertDenied(RecordRefund::class, $order, 'goodwill');
    commerceAssertDenied(RecordOwnRefund::class, $order, $payment, '119.00', 're_paths_1');

    expect(PaymentReversal::query()->count())->toBe(0)
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('refuses ResolveRemovedCartLines to anyone but the cart\'s payer, audited', function (): void {
    $this->withBrand();
    $cart = Cart::factory()->create();

    commerceAssertDenied(ResolveRemovedCartLines::class, $cart);
});

it('refuses the three mail Actions without their capability, audited', function (): void {
    $this->withBrand();
    $order = systemPathsOrder();
    $invoice = Invoice::factory()->forOrder($order)->create();
    $creditNote = CreditNote::factory()->create([
        'order_id' => $order->id,
        'billing_party' => $invoice->billing_party,
        'seller' => $invoice->seller,
    ]);

    commerceAssertDenied(SendInvoiceMail::class, $invoice);
    commerceAssertDenied(SendCreditNoteMail::class, $creditNote);
    commerceAssertDenied(SendSettlementInstructions::class, $order, SendSettlementInstructions::CONFIRM_ON_SITE);
});

it('refuses HandUnpaidReversalToDunning without RunDunning, audited, and leaves the invoice alone', function (): void {
    $this->withBrand();
    [$order, $reversal] = systemPathsReversedOrder();
    $invoice = Invoice::factory()->forOrder($order)->create(['dunning_level' => 2]);

    commerceAssertDenied(HandUnpaidReversalToDunning::class, $order, $reversal);

    expect($invoice->fresh()->dunning_level)->toBe(2);
});

it('refuses the two system-only placements to a person, audited', function (): void {
    $brand = $this->withBrand();

    commerceAssertDenied(PlaceOrderFromSettlementRequest::class, ...systemPathsSettlementRequest($brand));
    commerceAssertDenied(
        PlaceRegistrationLineInCart::class,
        brandId: (string) $brand->getKey(),
        registrantUserId: (string) Str::ulid(),
        registrationId: (string) Str::ulid(),
        requestKey: (string) Str::ulid(),
        lines: [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
    );

    expect(Order::query()->count())->toBe(0)
        ->and(CartLine::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Allows: the person with the capability in a resolved scope, or the system
// ---------------------------------------------------------------------------

it('lets only the system run a sweep, even for a person holding its capability', function (string $action, CommercePermission $capability, mixed $expected): void {
    $brand = paidInvoiceBrand();
    systemPathsAdmin($brand, [$capability]);

    expect(app(ActionDispatcher::class)->can($action))->toBeFalse();
    expect(fn () => app(ActionDispatcher::class)->dispatch($action))->toThrow(AuthorizationDenied::class);

    expect(systemPathsDispatcher()->dispatch($action))->toBe($expected);
})->with([
    'ExpireCarts' => [ExpireCarts::class, CommercePermission::ManageProducts, 0],
    'ExpireRegistrationOrders' => [ExpireRegistrationOrders::class, CommercePermission::ManageProducts, 0],
    'RaiseDunningLevel' => [RaiseDunningLevel::class, CommercePermission::RunDunning, ['overdue' => 0, 'raised' => 0]],
    'PurgeAbandonedCheckouts' => [PurgeAbandonedCheckouts::class, CommercePermission::ManageProducts, 0],
    'ReclassifyAbandonedOrders' => [ReclassifyAbandonedOrders::class, CommercePermission::ManageProducts, []],
]);

it('lets a person with IssueInvoices draw an invoice number inside a resolved console scope', function (): void {
    $brand = paidInvoiceBrand();
    systemPathsAdmin($brand, [CommercePermission::IssueInvoices]);

    $number = app(ActionDispatcher::class)->dispatch(DrawInvoiceNumber::class, (string) $brand->getKey());

    expect($number)->toBeString()->not->toBeEmpty()
        ->and((int) InvoiceNumberRange::withoutBrandScope()->where('brand_id', $brand->getKey())->sole()->counter)->toBe(1);
});

it('lets a person with IssueCreditNotes draw a credit-note number inside a resolved console scope', function (): void {
    $brand = paidInvoiceBrand();
    systemPathsAdmin($brand, [CommercePermission::IssueCreditNotes]);

    $number = app(ActionDispatcher::class)->dispatch(DrawCreditNoteNumber::class, (string) $brand->getKey());

    expect($number)->toBeString()->not->toBeEmpty()
        ->and((int) CreditNoteNumberRange::withoutBrandScope()->where('brand_id', $brand->getKey())->sole()->counter)->toBe(1);
});

it('refuses a number draw when the person holds the capability but no console scope was resolved', function (): void {
    $brand = paidInvoiceBrand();
    systemPathsAdmin($brand, [CommercePermission::IssueInvoices], resolve: false);

    expect(fn () => app(ActionDispatcher::class)->dispatch(DrawInvoiceNumber::class, (string) $brand->getKey()))
        ->toThrow(AuthorizationDenied::class);
    expect(InvoiceNumberRange::withoutBrandScope()->count())->toBe(0);
});

it('lets a person with IssueInvoices issue, then mark the invoice paid, inside a resolved console scope', function (): void {
    Queue::fake();
    $brand = paidInvoiceBrand();
    $order = systemPathsOrder(['status' => OrderStatus::Pending, 'paid_at' => null]);
    $seller = app(OperatorSettings::class)->sellerForBrand((string) $brand->getKey());
    systemPathsAdmin($brand, [CommercePermission::IssueInvoices]);
    $dispatcher = app(ActionDispatcher::class);

    $invoice = $dispatcher->dispatch(IssueInvoice::class, $order, $order->billing_party, $seller, termsDays: 7);
    $paid = $dispatcher->dispatch(MarkInvoicePaid::class, $invoice, systemPathsSnapshot());

    expect($invoice)->toBeInstanceOf(Invoice::class)
        ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and($paid->isPaid())->toBeTrue()
        ->and($paid->paid_provider)->toBe('stripe');
});

it('lets IssueInvoiceAtPlacement through for a person with IssueInvoices and issues nothing for an order that is not owed', function (): void {
    $brand = paidInvoiceBrand();
    $order = systemPathsOrder();
    systemPathsAdmin($brand, [CommercePermission::IssueInvoices]);

    $invoice = app(ActionDispatcher::class)->dispatch(IssueInvoiceAtPlacement::class, $order);

    expect($invoice)->toBeNull()
        ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(0);
});

it('answers a foreign operator\'s invoice with a model-not-found, not a write', function (): void {
    $home = paidInvoiceBrand();
    systemPathsAdmin($home, [CommercePermission::IssueInvoices]);

    $other = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $this->withBrand($other);
    $foreign = Invoice::factory()->forOrder(Order::factory()->create())->create();

    expect(fn () => app(ActionDispatcher::class)->dispatch(MarkInvoicePaid::class, $foreign, systemPathsSnapshot()))
        ->toThrow(ModelNotFoundException::class);
    expect($foreign->fresh()->isPaid())->toBeFalse();
});

it('lets a person with IssueCreditNotes issue a credit note for an invoiced order inside a resolved console scope', function (): void {
    Queue::fake();
    $brand = paidInvoiceBrand();
    $order = systemPathsOrder();
    Invoice::factory()->forOrder($order)->create();
    systemPathsAdmin($brand, [CommercePermission::IssueCreditNotes]);

    $creditNote = app(ActionDispatcher::class)->dispatch(IssueCreditNote::class, $order, IssueCreditNote::REASON_CANCELLATION);

    expect($creditNote)->toBeInstanceOf(CreditNote::class)
        ->and(CreditNote::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and($creditNote->total_gross)->toBe('119.00');
});

it('lets a person with IssueRefunds record a refund and its provider reversal inside a resolved console scope', function (): void {
    Queue::fake();
    $brand = paidInvoiceBrand();
    $order = systemPathsOrder();
    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'amount' => '119.00',
        'currency' => 'EUR',
    ]);
    systemPathsAdmin($brand, [CommercePermission::IssueRefunds]);
    $dispatcher = app(ActionDispatcher::class);

    $reversal = $dispatcher->dispatch(RecordOwnRefund::class, $order, $payment, '10.00', 're_paths_own');
    $after = $dispatcher->dispatch(
        RecordRefund::class,
        order: $order,
        reasonCode: 'goodwill',
        amount: '119.00',
        payment: $payment,
        providerReference: 're_paths_full',
    );

    expect($reversal)->toBeInstanceOf(PaymentReversal::class)
        ->and($reversal->kind)->toBe(ReversalKind::Refund)
        ->and($after->status)->toBe(OrderStatus::Refunded);
});

it('lets the payer — and only the payer — resolve the removed lines of their own cart', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $cart = Cart::factory()->forPayer((string) $payer->getKey())->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger);
    expect(fn () => app(ActionDispatcher::class)->dispatch(ResolveRemovedCartLines::class, $cart))
        ->toThrow(AuthorizationDenied::class);

    $this->actingAs($payer);
    expect(app(ActionDispatcher::class)->can(ResolveRemovedCartLines::class, $cart))->toBeTrue();
    expect(fn () => app(ActionDispatcher::class)->dispatch(ResolveRemovedCartLines::class, $cart))->not->toThrow(Throwable::class);

    expect(systemPathsDispatcher()->can(ResolveRemovedCartLines::class, $cart))->toBeTrue();
});

it('lets a person with the matching capability send the three mails inside a resolved console scope', function (): void {
    $brand = paidInvoiceBrand();
    $order = systemPathsOrder();
    $invoice = Invoice::factory()->forOrder($order)->create();
    $creditNote = CreditNote::factory()->create([
        'order_id' => $order->id,
        'billing_party' => $invoice->billing_party,
        'seller' => $invoice->seller,
    ]);
    systemPathsAdmin($brand, [CommercePermission::IssueInvoices, CommercePermission::IssueCreditNotes, CommercePermission::BookPayment]);
    Log::spy();
    $dispatcher = app(ActionDispatcher::class);

    // Neither document is archived yet: both mails log and skip, which proves
    // the dispatch reached `handle()`.
    $dispatcher->dispatch(SendInvoiceMail::class, $invoice);
    $dispatcher->dispatch(SendCreditNoteMail::class, $creditNote);
    // An order without a payer: the instructions mail is skipped and answers false.
    $sent = $dispatcher->dispatch(SendSettlementInstructions::class, $order, SendSettlementInstructions::CONFIRM_ON_SITE);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Invoice document not yet archived; skipping invoice mail.')->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Credit note document not yet archived; skipping credit note mail.')->once();
    expect($sent)->toBeFalse();
});

it('rejects an unknown settlement mail', function (): void {
    $this->withBrand();

    expect(fn () => systemPathsDispatcher()->dispatch(SendSettlementInstructions::class, systemPathsOrder(), 'no-such-mail'))
        ->toThrow(InvalidArgumentException::class);
});

it('lets a person with RunDunning hand a reversal to the dunning ladder, resetting its level', function (): void {
    $brand = paidInvoiceBrand();
    [$order, $reversal] = systemPathsReversedOrder();
    $invoice = Invoice::factory()->forOrder($order)->create([
        'overdue_at' => now()->subDays(30),
        'dunning_level' => 2,
        'dunning_raised_at' => now()->subDay(),
    ]);
    systemPathsAdmin($brand, [CommercePermission::RunDunning]);

    $handed = app(ActionDispatcher::class)->dispatch(HandUnpaidReversalToDunning::class, $order, $reversal);

    $fresh = $invoice->fresh();

    expect($handed?->id)->toBe($invoice->id)
        ->and($fresh->overdue_at->toDateString())->toBe($reversal->repay_due_on->toDateString())
        ->and($fresh->dunning_level)->toBe(0)
        ->and($fresh->dunning_raised_at)->toBeNull();
});

it('does nothing for an order that has no invoice to hand to dunning', function (): void {
    $this->withBrand();
    [$order, $reversal] = systemPathsReversedOrder();

    expect(systemPathsDispatcher()->dispatch(HandUnpaidReversalToDunning::class, $order, $reversal))->toBeNull();
});

it('lets the system place an order from a settlement request, and a cart line for a registration', function (): void {
    Event::fake([OrderPlaced::class]);
    $brand = paidInvoiceBrand();

    $order = systemPathsDispatcher()->dispatch(PlaceOrderFromSettlementRequest::class, ...systemPathsSettlementRequest($brand));

    $registrantUserId = (string) Str::ulid();
    $line = systemPathsDispatcher()->dispatch(
        PlaceRegistrationLineInCart::class,
        brandId: (string) $brand->getKey(),
        registrantUserId: $registrantUserId,
        registrationId: (string) Str::ulid(),
        requestKey: (string) Str::ulid(),
        lines: [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
    );

    expect($order)->toBeInstanceOf(Order::class)
        ->and($order->brand_id)->toBe((string) $brand->getKey())
        ->and($line)->toBeInstanceOf(CartLine::class)
        ->and($line->kind)->toBe(CartLineKind::Registration);
});

// ---------------------------------------------------------------------------
// Wiring: every system entry point names its actor, the moves happened
// ---------------------------------------------------------------------------

it('dispatches every system entry point under the actor name of spec section 3.3', function (string $file, string $actor): void {
    $source = file_get_contents(base_path('app-modules/commerce/src/'.$file));

    expect($source)->toContain("Actor::system('{$actor}')")
        ->and($source)->not->toContain('Gate::');
})->with([
    'expire carts' => ['Console/ExpireCartsCommand.php', 'commerce:expire-carts'],
    'expire registration orders' => ['Console/ExpireRegistrationOrdersCommand.php', 'commerce:expire-registration-orders'],
    'purge abandoned checkouts' => ['Console/PurgeAbandonedCheckoutsCommand.php', 'commerce:purge-abandoned-checkouts'],
    'reclassify abandoned orders' => ['Console/ReclassifyAbandonedOrdersCommand.php', 'commerce:reclassify-abandoned-orders'],
    'dunning' => ['Console/RunDunningSweep.php', 'commerce:dunning'],
    'unpaid reversals' => ['Console/CancelUnpaidReversals.php', 'commerce:cancel-unpaid-reversals'],
    'invoice numbering probe' => ['Console/ProbeInvoiceNumbering.php', 'commerce:probe-invoice-numbering'],
    'settlement requested' => ['Listeners/CreateOrderOnSettlementRequested.php', 'commerce:settlement-requested'],
    'order paid' => ['Listeners/IssueInvoiceOnOrderPaid.php', 'commerce:order-paid'],
    'settlement deferred' => ['Listeners/ConfirmDeferredSettlementOnOrderSettlementDeferred.php', 'commerce:settlement-deferred'],
    'quantity reduced' => ['Listeners/RefundUnitsOnRegistrationQuantityReduced.php', 'commerce:quantity-reduced'],
    'registration ended' => ['Listeners/WithdrawPayableOnRegistrationEnded.php', 'commerce:registration-ended'],
    'invoice document job' => ['Jobs/GenerateInvoiceDocument.php', 'commerce:documents'],
    'credit note document job' => ['Jobs/GenerateCreditNoteDocument.php', 'commerce:documents'],
    'deferred booking' => ['Settlement/Concerns/SettlesDeferredPaymentByBooking.php', 'commerce:deferred-booking'],
]);

it('keeps the check-in projection in its listener and the credit-note calculator out of src/Actions', function (): void {
    expect(class_exists('Konventix\\Commerce\\Actions\\ProjectCheckedInAdmission'))->toBeFalse()
        ->and(class_exists('Konventix\\Commerce\\Actions\\ResolveCreditNoteLines'))->toBeFalse()
        ->and(class_exists(ResolveCreditNoteLines::class))->toBeTrue()
        ->and(file_exists(base_path('app-modules/commerce/src/Actions/ProjectCheckedInAdmission.php')))->toBeFalse();
});

it('reads the waiting-room staff bypass from the actor, not from the Gate', function (): void {
    $source = file_get_contents(base_path('app-modules/commerce/src/WaitingRoom/CommerceWaitingRoomGate.php'));

    expect($source)->toContain('Actor::fromPrincipal($user)->can(Permission::ManageProducts)')
        ->and($source)->not->toContain('Gate::');
});

it('runs the order-paid and settlement-requested paths with nobody signed in (Review Focus 1)', function (): void {
    expect(auth()->check())->toBeFalse();

    $brand = paidInvoiceBrand();
    $registrationId = (string) Str::ulid();
    $registrantUserId = (string) Str::ulid();

    event(new RegistrationSettlementRequested(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: (string) $brand->getKey(),
        registrantUserId: $registrantUserId,
        settlement: 'instant',
        billingParty: [
            'organization_name' => null,
            'recipient_name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'address_line' => null,
            'postal_code' => null,
            'city' => null,
            'country_code' => 'DE',
            'vat_id' => null,
        ],
        lines: [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
        priceDisplay: 'gross',
        termsDays: 14,
        requestedAt: now()->toIso8601String(),
        requestKey: $registrationId,
    ));

    $line = CartLine::query()->where('kind', CartLineKind::Registration)->where('ref_id', $registrationId)->sole();

    expect(Cart::withoutBrandScope()->whereKey($line->cart_id)->value('payer_user_id'))->toBe($registrantUserId)
        ->and(auth()->check())->toBeFalse();

    $order = systemPathsOrder(['status' => OrderStatus::Pending, 'paid_at' => null]);

    $this->artisan('commerce:expire-carts')->assertSuccessful();
    $this->artisan('commerce:expire-registration-orders')->assertSuccessful();

    app(ActionDispatcher::class)->as(Actor::system('commerce:test'))->dispatch(RecordPaymentSuccess::class, Payment::factory()->create(['order_id' => $order->id, 'amount' => '119.00', 'currency' => $order->currency]));

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(Invoice::query()->where('order_id', $order->id)->exists())->toBeTrue();
});
