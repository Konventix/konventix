<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Coupons\CouponPricer;
use Konventix\Commerce\Coupons\CouponPricing;
use Konventix\Commerce\Coupons\CouponSubject;
use Konventix\Commerce\Coupons\GrossShares;
use Konventix\Commerce\Coupons\PricedLine;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\TaxCalculationData;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Commerce\Orders\OrderEventLink;
use Konventix\Commerce\Settlement\NoPaymentSettlementAdapter;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * Creates the order (and, for `settlement: invoice`, the invoice) from a
 * settlement request's scalar payload — without reading a single
 * Registration model (SPEC.md "Consumes", ADR-0004, ADR-0006).
 *
 * Takes primitives, not the event object: the thin
 * `CreateOrderOnSettlementRequested` listener unpacks it, mirroring
 * Admission's issuance pattern.
 *
 * Idempotent per settlement *request*, not per settled thing: a replayed
 * request finds the existing order (via `withoutBrandScope` scoped to the
 * payload's own `brandId`, ADR-0010's escape hatch) and creates nothing,
 * while a genuinely new request against the same registration creates a
 * second order. ADR-0036 made that distinction load-bearing — an amendment
 * is a delta order against a registration that already has one, and
 * "`settles_id` exists" would have swallowed it.
 *
 * It also prices the coupon codes a registration reserved (coupons spec §6,
 * #440) and pays a €0 result at placement (§8). The reservation pinned the
 * right to the code; the amounts are computed here, against the price
 * actually charged and the real billing party, and written as the order's
 * `order_line_discounts`. Only the registration's own first request (and a
 * "Pay now" re-request, ADR-0081) takes the reservations that no order
 * carries yet — an amendment's delta is a separate charge no code was
 * entered for, and a code is never reserved twice for one registration.
 *
 * Currency comes from the brand (fixed per brand — decision log Round 6,
 * D-BATCH); tax treatment from the operator's election and the billing
 * party's VAT evidence (ADR-0030), both resolved through Platform's
 * `OperatorSettings` doorway rather than any foreign Eloquent model.
 */
final class PlaceOrderFromSettlementRequest implements AuthorizesRows, AuthorizingAction
{
    private const string SETTLES_REGISTRATION = 'registration';

    public static function capability(): BackedEnum
    {
        return Permission::IssueInvoices;
    }

    /**
     * Registration's settlement request reaches this only through
     * `commerce:settlement-requested`.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function __construct(
        private readonly TaxCalculator $taxCalculator,
        private readonly OperatorSettings $operatorSettings,
        private readonly IssueInvoice $issueInvoice,
        private readonly CouponPricer $couponPricer,
        private readonly NoPaymentSettlementAdapter $noPayment,
        private readonly RecordPaymentSuccess $recordPaymentSuccess,
    ) {}

    /**
     * @param  array{
     *     organization_name: string|null,
     *     recipient_name: string|null,
     *     email: string|null,
     *     address_line: string|null,
     *     postal_code: string|null,
     *     city: string|null,
     *     country_code: string|null,
     *     vat_id: string|null,
     * }  $billingParty
     * @param  list<array{label: string, quantity: int, unit_amount_net: numeric-string, tax_class: string}>  $lines
     * @param  array<string, mixed>  $bindingContext  opaque scalars from the request, stored; read only for coupon targeting (R2)
     * @param  bool  $payAgain  ADR-0081's "Pay now" re-request; it re-uses reservations no order carries
     */
    public function handle(
        string $registrationId,
        string $brandId,
        string $settlement,
        array $billingParty,
        array $lines,
        string $priceDisplay,
        int $termsDays,
        string $requestKey,
        ?string $payerUserId = null,
        array $bindingContext = [],
        bool $payAgain = false,
    ): Order {
        $existing = Order::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('settles_type', self::SETTLES_REGISTRATION)
            ->where('settles_id', $registrationId)
            ->where('request_key', $requestKey)
            ->first();

        if ($existing !== null) {
            // A replay that finally names the payer (ADR-0044) fills the
            // column rather than creating a second order.
            if ($existing->payer_user_id === null && $payerUserId !== null) {
                $existing->forceFill(['payer_user_id' => $payerUserId])->save();
            }

            return $existing;
        }

        return DB::transaction(function () use ($registrationId, $brandId, $settlement, $billingParty, $lines, $priceDisplay, $termsDays, $requestKey, $payerUserId, $bindingContext, $payAgain): Order {
            $seller = $this->operatorSettings->sellerForBrand($brandId);
            $party = BillingPartyData::ofEventPayload($billingParty);

            $calculation = $this->taxCalculator->calculate(
                lines: $lines,
                operatorSmallBusinessScheme: $seller->smallBusinessScheme,
                billingVatId: $party->vatId,
                billingCountryCode: $party->countryCode,
            );

            // Coupons spec §6 (#440): the codes the registrant reserved on the
            // form — or carried over from the waitlist — are priced here. A
            // coupon that expired since the reservation still applies: the
            // reservation pinned the right, so no validation runs again.
            $redemptions = $requestKey === $registrationId || $payAgain
                ? $this->reservedRedemptions($brandId, $registrationId)
                : new EloquentCollection;
            $base = $calculation;
            $pricing = null;

            if ($redemptions->isNotEmpty()) {
                $pricing = $this->priceCoupons($brandId, $redemptions, $lines, $base, $priceDisplay, $bindingContext);

                $calculation = $this->taxCalculator->calculate(
                    lines: array_map(fn (array $line, int $index): array => [
                        ...$line,
                        'discount_net' => $pricing->discountNetFor(self::lineKey($index)),
                    ], $lines, array_keys($lines)),
                    operatorSmallBusinessScheme: $seller->smallBusinessScheme,
                    billingVatId: $party->vatId,
                    billingCountryCode: $party->countryCode,
                );
            }

            $order = new Order([
                'settles_type' => self::SETTLES_REGISTRATION,
                'settles_id' => $registrationId,
                // #359 (R3/R7): the registration's event, from Commerce's read model.
                'event_id' => OrderEventLink::eventIdFor([$registrationId]),
                'request_key' => $requestKey,
                'payer_user_id' => $payerUserId,
                // Snapshotted for every settlement kind (ADR-0048), not just
                // `invoice`: a card-paid order needs a billing party too,
                // the moment `OrderPaid` issues its own Rechnung.
                'billing_party' => $party,
                'status' => OrderStatus::Pending,
                'currency' => $this->operatorSettings->currencyForBrand($brandId),
                'total_net' => $calculation->totalNet,
                'total_tax' => $calculation->totalTax,
                'total_gross' => $calculation->totalGross,
                'tax_treatment' => $calculation->treatment,
                'price_display' => $priceDisplay,
            ]);
            // brand_id from the payload, not ambient context (ADR-0010).
            $order->brand_id = $brandId;
            $order->save();

            /** @var array<string, OrderLine> $orderLines */
            $orderLines = [];

            foreach ($calculation->lines as $index => $line) {
                $orderLine = $order->lines()->make([
                    'position' => $index + 1,
                    'label' => $line->label,
                    'settles_kind' => self::SETTLES_REGISTRATION,
                    'settles_ref' => $registrationId,
                    'quantity' => $line->quantity,
                    'unit_amount_net' => $line->unitAmountNet,
                    'tax_class' => $line->taxClass,
                    'tax_rate' => $line->taxRate,
                    // ADR-0079: the list price stays on the line; what the
                    // codes took off is the line's allowance.
                    'discount_net' => $line->discountNet,
                    'line_net' => $line->lineNet,
                    'line_tax' => $line->lineTax,
                    'line_gross' => $line->lineGross,
                    // ADR-0066 D-CPL-06: the request's own bag, stored
                    // opaquely on every line of the order it produced. Null
                    // where the request carried none, which is what an
                    // older queued payload replays as.
                    'binding_context' => $bindingContext === [] ? null : $bindingContext,
                ]);
                $orderLine->brand_id = $brandId;
                $orderLine->save();
                $orderLines[self::lineKey($index)] = $orderLine;
            }

            if ($pricing !== null) {
                $this->attachRedemptions($order, $redemptions, $pricing, $orderLines, $base, $calculation);
            }

            event(new OrderPlaced(
                orderId: $order->id,
                brandId: $brandId,
                settlesType: self::SETTLES_REGISTRATION,
                settlesId: $registrationId,
                totalNet: $calculation->totalNet,
                totalGross: $calculation->totalGross,
                currency: $order->currency,
                placedAt: now()->toIso8601String(),
            ));

            if ($settlement === 'invoice') {
                $this->issueInvoice->handle($order, $party, $seller, $termsDays);
            }

            // Coupons spec §8: a code that took the whole price off leaves
            // nothing to pay — the order settles at once without a provider
            // (method `none`), and `OrderPaid` marks the invoice paid, spends
            // the code and confirms an on-payment registration as for any
            // paid order. Only on the coupon path: an order that was €0
            // before any code keeps today's behaviour.
            if ($pricing !== null && bccomp($calculation->totalGross, '0', 2) === 0) {
                $this->recordPaymentSuccess->handle($this->noPayment->openPayment($order));
            }

            return $order;
        });
    }

    private static function lineKey(int $index): string
    {
        return 'line-'.$index;
    }

    /**
     * The registration's reservations no order carries yet, in the order
     * they were made. Locked: two requests for one registration must not
     * both attach them.
     *
     * @return EloquentCollection<int, CouponRedemption>
     */
    private function reservedRedemptions(string $brandId, string $registrationId): EloquentCollection
    {
        return CouponRedemption::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $registrationId)
            ->whereNull('order_id')
            ->where('state', CouponRedemptionState::Reserved)
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  EloquentCollection<int, CouponRedemption>  $redemptions
     * @param  list<array{label: string, quantity: int, unit_amount_net: numeric-string, tax_class: string}>  $lines
     * @param  array<string, mixed>  $bindingContext
     */
    private function priceCoupons(
        string $brandId,
        EloquentCollection $redemptions,
        array $lines,
        TaxCalculationData $base,
        string $priceDisplay,
        array $bindingContext,
    ): CouponPricing {
        $coupons = Coupon::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $redemptions->pluck('coupon_id')->unique()->values()->all())
            ->with(['targets' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->get()
            ->keyBy('id');

        // Targeting reads the request's own bag (R2): the event and the
        // type are what `RequestSettlement` put there.
        $typeIds = $bindingContext['registration_type_ids'] ?? [];
        $subject = new CouponSubject(
            eventId: is_string($bindingContext['event_id'] ?? null) ? $bindingContext['event_id'] : null,
            registrationTypeId: is_array($typeIds) && is_string($typeIds[0] ?? null) ? $typeIds[0] : null,
            productId: null,
            variantId: null,
        );

        $priced = [];

        foreach ($lines as $index => $line) {
            $priced[] = new PricedLine(
                key: self::lineKey($index),
                position: $index + 1,
                unitAmountNet: $line['unit_amount_net'],
                quantity: $line['quantity'],
                taxRate: $base->lines[$index]->taxRate,
                display: $priceDisplay === 'net' ? 'net' : 'gross',
                subject: $subject,
            );
        }

        return $this->couponPricer->price(
            $priced,
            array_values($redemptions
                ->map(fn (CouponRedemption $redemption): ?Coupon => $coupons->get($redemption->coupon_id))
                ->filter()
                ->all()),
        );
    }

    /**
     * Each redemption joins the order with its share of every line it
     * discounted (`order_line_discounts`, ADR-0079) and its final amounts.
     * A redemption whose coupon found nothing to discount any more still
     * joins, at zero: the reservation was the use.
     *
     * A line's gross reduction is shared over its allowances cumulatively
     * (`GrossShares`, the same split the cart and `ReserveCouponRedemptions`
     * use), so the allowances sum to exactly its list gross minus its
     * `line_gross`.
     *
     * @param  EloquentCollection<int, CouponRedemption>  $redemptions
     * @param  array<string, OrderLine>  $orderLines
     */
    private function attachRedemptions(
        Order $order,
        EloquentCollection $redemptions,
        CouponPricing $pricing,
        array $orderLines,
        TaxCalculationData $base,
        TaxCalculationData $final,
    ): void {
        /** @var array<string, numeric-string> $grossShares couponId|lineKey => gross */
        $grossShares = [];

        foreach ($orderLines as $key => $line) {
            $index = (int) substr((string) $key, strlen('line-'));
            $onLine = array_values(array_filter(
                $pricing->allocations,
                static fn ($allocation): bool => $allocation->lineKey === (string) $key && bccomp($allocation->discountNet, '0', 2) === 1,
            ));
            $netByCoupon = [];

            foreach ($onLine as $allocation) {
                $netByCoupon[$allocation->couponId] = $allocation->discountNet;
            }

            foreach (GrossShares::split(bcsub($base->lines[$index]->lineGross, $final->lines[$index]->lineGross, 2), $netByCoupon) as $couponId => $share) {
                $grossShares[$couponId.'|'.$key] = $share;
            }
        }

        foreach ($redemptions as $redemption) {
            $net = '0.00';
            $gross = '0.00';

            foreach ($pricing->allocations as $allocation) {
                if ($allocation->couponId !== (string) $redemption->coupon_id || bccomp($allocation->discountNet, '0', 2) === 0) {
                    continue;
                }

                $allocationGross = $grossShares[$allocation->couponId.'|'.$allocation->lineKey];

                (new OrderLineDiscount)->forceFill([
                    'brand_id' => $order->brand_id,
                    'order_line_id' => $orderLines[$allocation->lineKey]->getKey(),
                    'coupon_redemption_id' => $redemption->getKey(),
                    'discount_net' => $allocation->discountNet,
                    'discount_gross' => $allocationGross,
                ])->save();

                $net = bcadd($net, $allocation->discountNet, 2);
                $gross = bcadd($gross, $allocationGross, 2);
            }

            $redemption->forceFill([
                'order_id' => $order->getKey(),
                'discount_net' => $net,
                'discount_gross' => $gross,
                'currency' => $order->currency,
            ])->save();
        }
    }
}
