<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Actions\RaiseDunningLevel;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Actions\SaveProductCategory;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\ProductVariantData;
use Konventix\Commerce\Data\SaveProductCategoryData;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Enums\PriceDisplay;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\RegistrationType;

/**
 * The money-moving slice of the demo: a priced, invoice-settled "Supporter"
 * type whose registrations flow through the real settlement chain —
 * SubmitRegistration confirms, RequestSettlement emits, Commerce places the
 * order and issues the invoice (ADR-0006) — then every second invoice gets a
 * manual bank-transfer payment booked, leaving the rest open for the
 * dunning/receivables views.
 *
 * On top of the orders, the surrounding configuration the money screens read:
 * settlement accounts (a connected bank-transfer one and a disconnected PSP,
 * so both states render), the operator's DATEV bookkeeping numbers, one
 * credit note against a paid order, and a dunning pass that raises whatever
 * is genuinely overdue.
 *
 * Idempotent on the Supporter type's existence, mirroring how events are
 * skipped wholesale: re-running must not double-submit registrations.
 */
final class DemoCommerceSeeder
{
    public function __construct(
        private readonly SubmitRegistration $submit,
        private readonly BookPayment $bookPayment,
        private readonly IssueCreditNote $issueCreditNote,
        private readonly RaiseDunningLevel $raiseDunning,
        private readonly SaveProduct $saveProduct,
        private readonly SaveProductCategory $saveProductCategory,
        private readonly TicketHolding $ticketHolding,
    ) {}

    /**
     * Bank transfer connected, a PSP left disconnected. The disconnected row
     * is the point: the settlement-accounts screen exists to connect and
     * disconnect, and a screen with only happy rows shows neither.
     *
     * Scoped by the brand in context, like every other brand-owned write here
     * (ADR-0010) — no brand argument to get wrong.
     */
    public function seedSettlementAccounts(): void
    {
        if (SettlementAccount::query()->exists()) {
            return;
        }

        SettlementAccount::factory()->create([
            'label' => 'Bank transfer (Sparkasse)',
        ]);

        SettlementAccount::factory()
            ->provider(SettlementAccount::PROVIDER_STRIPE)
            ->disconnected()
            ->create(['label' => 'Stripe (was connected in 2025)']);
    }

    /**
     * DATEV export numbers, which the bookkeeping screen refuses to export
     * without. Operator-scoped, not brand-scoped: the books belong to the
     * legal entity (ADR-0016).
     */
    public function seedBookkeepingSettings(?Operator $operator): void
    {
        if ($operator === null) {
            return;
        }

        BookkeepingSettings::query()->firstOrCreate(
            ['operator_id' => $operator->getKey()],
            ['consultant_number' => 12345, 'client_number' => 67890],
        );
    }

    /**
     * The shop (ADR-0047, Task 8) — a per-brand feature with no module gate
     * behind it, so it only ever demonstrates as "on for a LAN, off for a
     * trade fair" the same way the gateable modules already do (this seed's
     * one structural difference is deliberately never duplicated elsewhere).
     * A LAN party sells merch to its players; a trade fair's registration
     * catalogue is the whole story for it here.
     *
     * The two products go through the real `SaveProduct` action — variants
     * and all — rather than factory rows, so the console and the public
     * shop both render against what a real save produces. One stays in
     * stock; the other's sole variant is created with zero capacity, which
     * is what `Product::isSoldOut()` actually reads — not a fixture flag.
     *
     * The two products sit under two categories (F5a, D-COM-33), made through
     * the real `SaveProductCategory` action like the products themselves, so
     * the category console and the grouped shop have rows to render against.
     *
     * F5b (D-COM-21, D-COM-28, ADR-0087): a "Drinks" category with Club-Mate
     * to collect at the first event's pickup point (`pickup_at_event`, two
     * sizes, a deposit — the SX31 pre-order's shape; `seedPickupPoint()` in
     * the Resources seed draws the point), and a lanyard collected at the
     * operator's address (`pickup`). Both go through `SaveProduct` too.
     *
     * Idempotent on any product already existing for the brand, and a
     * no-op outright for a brand this archetype does not sell merch for.
     */
    public function seedShop(Brand $brand, EventArchetype $archetype, ?Event $event): void
    {
        if ($archetype !== EventArchetype::Lan) {
            return;
        }

        if (Product::query()->exists()) {
            return;
        }

        $apparel = $this->saveProductCategory->handle($brand, null, new SaveProductCategoryData(
            name: 'Apparel',
            slug: 'apparel',
            position: 1,
            description: 'Wear the event.',
        ));
        $prints = $this->saveProductCategory->handle($brand, null, new SaveProductCategoryData(
            name: 'Prints',
            slug: 'prints',
            position: 2,
        ));

        $this->saveProduct->handle($brand, null, new SaveProductData(
            name: 'Event T-Shirt',
            slug: 'event-t-shirt',
            description: "Soft cotton tee with this year's line-up on the back.",
            eventId: $event?->getKey(),
            imageMediaId: null,
            taxClass: TaxClass::Standard,
            unitAmountNet: '19.00',
            priceDisplay: PriceDisplay::Gross,
            published: true,
            stockCapacity: null,
            variants: [
                new ProductVariantData(id: null, label: 'S', sku: null, unitAmountNet: null, stockCapacity: 30, position: 0),
                new ProductVariantData(id: null, label: 'M', sku: null, unitAmountNet: null, stockCapacity: 40, position: 1),
                new ProductVariantData(id: null, label: 'L', sku: null, unitAmountNet: null, stockCapacity: 20, position: 2),
            ],
            categoryId: $apparel->getKey(),
        ));

        // Sold out on purpose: the shop's badge and the disabled variant
        // select both need a real zero-stock row to render against, not a
        // fixture flag. `stockCapacity: 0` on the implicit variant is what
        // does that — SaveProductData carries no `stockConsumed`, since a
        // save can only ever set capacity.
        $this->saveProduct->handle($brand, null, new SaveProductData(
            name: 'Limited Edition Poster',
            slug: 'limited-edition-poster',
            description: 'Numbered print, one per attendee — this run is gone.',
            eventId: $event?->getKey(),
            imageMediaId: null,
            taxClass: TaxClass::Reduced,
            unitAmountNet: '12.00',
            priceDisplay: PriceDisplay::Net,
            published: true,
            stockCapacity: 0,
            variants: [],
            categoryId: $prints->getKey(),
        ));

        if ($event === null) {
            return;
        }

        $drinks = $this->saveProductCategory->handle($brand, null, new SaveProductCategoryData(
            name: 'Drinks',
            slug: 'drinks',
            position: 3,
            description: 'Pre-order now, collect at the event.',
        ));

        $this->saveProduct->handle($brand, null, new SaveProductData(
            name: 'Club-Mate',
            slug: 'club-mate',
            description: 'Collected at the Infopoint once you are on site.',
            eventId: $event->getKey(),
            imageMediaId: null,
            taxClass: TaxClass::Standard,
            unitAmountNet: '1.85',
            priceDisplay: PriceDisplay::Gross,
            published: true,
            stockCapacity: null,
            variants: [
                new ProductVariantData(id: null, label: '0,33 l', sku: null, unitAmountNet: null, stockCapacity: 200, position: 0),
                // D-COM-34: deposits are entered gross — 20 × 0.08 for the
                // bottles plus 1.50 for the crate.
                new ProductVariantData(id: null, label: 'Kasten 20 × 0,5 l', sku: null, unitAmountNet: '25.00', stockCapacity: 30, position: 1, depositGross: '3.10'),
            ],
            categoryId: $drinks->getKey(),
            depositGross: '0.15',
            fulfillmentType: FulfillmentType::PickupAtEvent,
        ));

        $this->saveProduct->handle($brand, null, new SaveProductData(
            name: 'Lanyard',
            slug: 'lanyard',
            description: 'Collected at the organiser’s office.',
            eventId: null,
            imageMediaId: null,
            taxClass: TaxClass::Standard,
            unitAmountNet: '4.20',
            priceDisplay: PriceDisplay::Gross,
            published: true,
            stockCapacity: 100,
            variants: [],
            categoryId: $apparel->getKey(),
            fulfillmentType: FulfillmentType::Pickup,
        ));
    }

    /**
     * @param  Collection<int, User>  $members
     */
    public function handle(Brand $brand, Event $event, Collection $members, int $registrations): void
    {
        $alreadySeeded = RegistrationType::query()
            ->where('event_id', $event->getKey())
            ->where('name', 'Supporter')
            ->exists();

        if ($alreadySeeded) {
            return;
        }

        $supporter = RegistrationType::factory()
            ->forEvent($event->getKey())
            ->settlement(RegistrationSettlement::Invoice)
            ->priced(unitAmountNet: '49.00')
            ->create(['name' => 'Supporter', 'terms_days' => 14]);

        if ($members->isEmpty() || $registrations === 0) {
            return;
        }

        // Roughly a third of the visitor volume upgrades to a paid ticket.
        $supporterCount = min(max(1, intdiv($registrations, 3)), $members->count());

        $members->random($supporterCount)->values()
            ->each(function (User $user, int $index) use ($supporter): void {
                // Invoice settlement requires the full billing party at
                // submission (a legally valid invoice needs an address).
                $registration = $this->submit->handle($supporter, $user->getKey(), new SubmitRegistrationData(
                    organizationName: fake()->boolean(30) ? fake()->company() : null,
                    billingRecipientName: $user->name,
                    billingEmail: $user->email,
                    billingAddressLine: fake()->streetAddress(),
                    billingPostalCode: fake()->postcode(),
                    billingCity: fake()->city(),
                    billingCountryCode: 'DE',
                ));

                // Every second invoice is settled by bank transfer through
                // the real adapter chain; the rest stay open receivables.
                if ($index % 2 === 0) {
                    $order = Order::query()
                        ->where('settles_id', $registration->id)
                        ->first();

                    if ($order !== null) {
                        $this->bookPayment->handle($order, PaymentMethod::BankTransfer, (string) $order->total_gross, now());
                    }
                }
            });

        $this->seedCreditNote();
        $this->seedDunning($brand);
    }

    /**
     * F5c (D-COM-22): one paid pre-order of the event's drinks, bought by a
     * member who holds a ticket and paid by booking, so the pickup order
     * page, the code, the QR and the lookup have a real row. Seeded after the
     * shop and the tickets exist, and after the credit note of `handle()` has
     * taken its order (a refunded pickup order would show no code).
     *
     * The order is written the way `PlaceOrderFromCart` writes a goods order
     * — one goods line at the product's price and the standard rate, the
     * stock taken, the buyer's ticket bound — without going through the
     * checkout, which needs a settlement account that offers an online way to
     * pay and the demo brand has none; the payment is the real booking
     * (`BookPayment` → `RecordPaymentSuccess`), so the line status, the
     * pickup code and the mails come from the code a production payment runs.
     * Skipped for an event that sells no drinks and when no member holds a
     * ticket; idempotent on any pickup order already standing.
     *
     * @param  Collection<int, User>  $members
     */
    public function seedPickupOrder(Brand $brand, ?Event $event, Collection $members): void
    {
        if ($event === null || Order::query()->where('fulfillment_type', FulfillmentType::PickupAtEvent->value)->exists()) {
            return;
        }

        $drinks = Product::query()
            ->where('event_id', $event->getKey())
            ->where('fulfillment_type', FulfillmentType::PickupAtEvent->value)
            ->first();
        $variant = $drinks?->variants()->orderBy('position')->first();

        // A member who bought a Supporter ticket and now orders drinks is the
        // natural buyer; without one, any ticket holder will do.
        $payers = Order::query()->where('settles_type', 'registration')->whereNotNull('payer_user_id')->pluck('payer_user_id');
        $candidates = $members->sortByDesc(fn (User $user): int => $payers->contains($user->getKey()) ? 1 : 0)->values();

        $buyer = null;
        $admissionId = null;

        foreach ($candidates as $member) {
            $admissionId = $this->ticketHolding->admissionIdFor((string) $member->getKey(), (string) $event->getKey());

            if ($admissionId !== null) {
                $buyer = $member;

                break;
            }
        }

        if ($drinks === null || $variant === null || $buyer === null) {
            return;
        }

        $quantity = 6;
        $net = bcmul($variant->unit_amount_net ?? $drinks->unit_amount_net, (string) $quantity, 2);
        $tax = bcdiv(bcmul($net, '19', 4), '100', 2);
        $gross = bcadd($net, $tax, 2);

        $order = Order::factory()->forPayer($buyer->getKey())->settles('cart', (string) Str::ulid())->create([
            'event_id' => $event->getKey(),
            'fulfillment_type' => FulfillmentType::PickupAtEvent,
            'admission_id' => $admissionId,
            'billing_party' => BillingPartyData::ofAccount($buyer->name, $buyer->email),
            'total_net' => $net,
            'total_tax' => $tax,
            'total_gross' => $gross,
            'tax_treatment' => TaxTreatment::Standard,
            'price_display' => 'gross',
        ]);

        OrderLine::factory()->forOrder($order)->create([
            'label' => $drinks->name.' '.$variant->label,
            'settles_kind' => 'product',
            'settles_ref' => $variant->getKey(),
            'quantity' => $quantity,
            'unit_amount_net' => $variant->unit_amount_net ?? $drinks->unit_amount_net,
            'line_net' => $net,
            'line_tax' => $tax,
            'line_gross' => $gross,
        ]);

        $variant->consumeStock($quantity);

        $this->bookPayment->handle($order, PaymentMethod::BankTransfer, $gross, now());
    }

    /**
     * One credit note against a paid order — the only legal way to correct an
     * issued invoice (ADR-0031), and the row the credit-note number range
     * exists for.
     */
    private function seedCreditNote(): void
    {
        if (CreditNote::query()->exists()) {
            return;
        }

        $invoice = Invoice::query()
            ->whereIn('order_id', Order::query()->where('status', OrderStatus::Paid)->select('id'))
            ->first();

        if ($invoice === null) {
            return;
        }

        /** @var Order|null $order */
        $order = Order::query()->whereKey($invoice->order_id)->first();

        if ($order === null) {
            return;
        }

        $this->issueCreditNote->handle(
            $order,
            IssueCreditNote::REASON_REFUND,
            reasonNote: 'Cancelled within the withdrawal period.',
        );
    }

    /**
     * One receivable that went out three weeks ago and was never paid, then
     * a real dunning pass over it. The due date is back-dated rather than the
     * dunning level written directly: `RaiseDunningLevel` is what decides the
     * level from the age, emits `InvoiceOverdue`/`DunningLevelRaised` and
     * sends the reminder — writing the level by hand would produce a row that
     * looks right and behaves like nothing ever happened.
     */
    private function seedDunning(Brand $brand): void
    {
        $stale = Invoice::query()
            ->whereNull('overdue_at')
            ->whereIn('order_id', Order::query()->where('status', OrderStatus::Pending)->select('id'))
            ->first();

        $stale?->forceFill([
            'issued_on' => now()->subDays(35),
            'due_on' => now()->subDays(21),
        ])->save();

        $this->raiseDunning->handle($brand->getKey());
    }
}
