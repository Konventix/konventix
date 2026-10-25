<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ApplyCouponCode;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Identity\Models\User;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use LogicException;

/**
 * The buyer's path, step by step, exactly as the public pages walk it: the
 * registration form (`SubmitRegistration`), the line Commerce puts into the
 * buyer's cart for an `instant` type (#210), the cart checkout with the
 * chosen way to pay (`PlaceOrderFromCart`, ADR-0047 point 4), and the money
 * an organiser books when the transfer arrives or the guest pays at the
 * door (`BookPayment`, ADR-0071).
 *
 * Every step is dispatched as the module's showcase actor
 * (`registration:showcase-seed`, `commerce:showcase-seed`), which passes the
 * buyer and console guards the way the person themselves would. Runs under
 * whatever clock the caller set ({@see ShowcaseContext::clock()}), so a past
 * purchase reads like history. The checkout's consent declaration
 * (`CheckoutConsentGiven`) is the cart controller's and is not replayed:
 * which texts apply is the Compliance slice's.
 */
final class TicketingCheckout
{
    public function __construct(private readonly TicketingAddresses $addresses) {}

    /**
     * The registration form, submitted: the minimum-age box ticked where the
     * type asks for it, the legal texts accepted, the billing party filled
     * in for an invoice type.
     *
     * @param  list<string>  $couponCodes  only read for an invoice type (coupons spec §6)
     */
    public function register(
        ShowcaseContext $context,
        RegistrationType $type,
        User $buyer,
        int $quantity = 1,
        ?string $invitationToken = null,
        ?string $organizationName = null,
        array $couponCodes = [],
    ): Registration {
        $invoice = $type->settlement->value === 'invoice';
        $address = $invoice ? $this->addresses->for($buyer) : null;

        /** @var Registration */
        return $context->as('registration')->dispatch(
            SubmitRegistration::class,
            $type,
            (string) $buyer->getKey(),
            new SubmitRegistrationData(
                organizationName: $organizationName,
                billingRecipientName: $invoice ? $buyer->name : null,
                billingEmail: $invoice ? $buyer->email : null,
                billingAddressLine: $address['addressLine'] ?? null,
                billingPostalCode: $address['postalCode'] ?? null,
                billingCity: $address['city'] ?? null,
                billingCountryCode: $address === null ? null : 'DE',
                quantity: $quantity,
                acceptedEntryConditionIds: $this->conditionIdsOf($type),
                acceptedLegalTexts: true,
                couponCodes: $couponCodes,
            ),
            $invitationToken,
        );
    }

    /**
     * Checks the buyer's open cart out through the chosen way to pay: a
     * settlement account (bank transfer, at the entrance) or the invoice
     * route (#619). The billing party is the account's name and address;
     * the postal address goes with it when the invoice or the 250 € ceiling
     * of §33 UStDV asks for one (#4).
     */
    public function checkout(
        ShowcaseContext $context,
        User $buyer,
        string $provider,
        ?string $couponCode = null,
        bool $withAddress = false,
    ): Order {
        $cart = $this->openCartOf($context, $buyer)
            ?? throw new LogicException("The showcase buyer [{$buyer->email}] has no open cart to check out.");

        if ($couponCode !== null) {
            $context->as('commerce')->dispatch(ApplyCouponCode::class, $cart, $couponCode);
        }

        $route = $provider === InvoiceRoute::KEY ? new InvoiceRoute : $this->account($context, $provider);
        $address = $withAddress || $provider === InvoiceRoute::KEY ? $this->addresses->for($buyer) : null;

        $context->as('commerce')->dispatch(
            PlaceOrderFromCart::class,
            $cart,
            $route,
            fn (Order $order): string => route('commerce.mine.show', ['order' => $order->getKey()]),
            BillingPartyData::ofAccount(
                (string) $buyer->name,
                (string) $buyer->email,
                $address['addressLine'] ?? null,
                $address['postalCode'] ?? null,
                $address['city'] ?? null,
                $address === null ? null : 'DE',
            ),
        );

        /** @var Order */
        return Order::query()->whereKey($cart->refresh()->checked_out_order_id)->firstOrFail();
    }

    /**
     * Goods into the buyer's cart (opened if needed), the way the product
     * page's buy button does.
     */
    public function addToCart(ShowcaseContext $context, User $buyer, ProductVariant $variant, int $quantity): void
    {
        /** @var Cart $cart */
        $cart = $context->as('commerce')->dispatch(OpenCart::class, (string) $context->brand()->getKey(), (string) $buyer->getKey());

        $context->as('commerce')->dispatch(AddProductToCart::class, $cart, $variant, $quantity);
    }

    /**
     * An organiser books the transfer that arrived (or the money taken at
     * the door) against the order, for its whole amount.
     */
    public function book(ShowcaseContext $context, Order $order, PaymentMethod $method = PaymentMethod::BankTransfer, ?string $reference = null): Order
    {
        /** @var Order */
        return $context->as('commerce')->dispatch(
            BookPayment::class,
            $order->refresh(),
            $method,
            (string) $order->total_gross,
            CarbonImmutable::now(),
            $reference,
        );
    }

    /**
     * The order that settles a registration: its cart order, or the direct
     * order of an invoice-only type.
     */
    public function orderFor(Registration $registration): ?Order
    {
        $orderId = OrderLine::query()
            ->where('settles_kind', 'registration')
            ->where('settles_ref', $registration->getKey())
            ->value('order_id');

        if ($orderId !== null) {
            return Order::query()->whereKey($orderId)->first();
        }

        return Order::query()
            ->where('settles_type', 'registration')
            ->where('settles_id', $registration->getKey())
            ->latest('created_at')
            ->first();
    }

    public function account(ShowcaseContext $context, string $provider): SettlementAccount
    {
        return SettlementAccount::liveAccountsFor((string) $context->brand()->getKey())->firstWhere('provider', $provider)
            ?? throw new LogicException("The showcase brand has no live {$provider} account.");
    }

    private function openCartOf(ShowcaseContext $context, User $buyer): ?Cart
    {
        return Cart::query()
            ->where('brand_id', $context->brand()->getKey())
            ->where('payer_user_id', $buyer->getKey())
            ->where('status', CartStatus::Open)
            ->first();
    }

    /**
     * Every entry condition the type demands: the buyer ticks each box.
     *
     * @return list<string>
     */
    private function conditionIdsOf(RegistrationType $type): array
    {
        $conditions = $type->entryConditions();

        return array_values(array_map('strval', $conditions->pluck($conditions->getRelated()->getQualifiedKeyName())->all()));
    }
}
