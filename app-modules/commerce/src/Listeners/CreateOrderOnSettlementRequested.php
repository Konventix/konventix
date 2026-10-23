<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\PlaceOrderFromSettlementRequest;
use Konventix\Commerce\Actions\PlaceRegistrationLineInCart;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Events\RegistrationSettlementRequested;

/**
 * The trigger that wakes Commerce from dormancy (SPEC.md "Activation",
 * ADR-0026): a registration type declared a settlement that moves money.
 * Registered in `CommerceServiceProvider::registerListeners()`.
 *
 * `Konventix\Registration\Events\RegistrationSettlementRequested` is the
 * one Registration class this module imports, allowed because events are
 * the public contract between modules (ADR-0004) —
 * `tests/RegistrationImportBoundaryTest.php` exempts exactly the `Events\`
 * sub-namespace, mirroring Admission's boundary test. Everything past this
 * line sees only the scalar payload.
 *
 * ADR-0080 (amending ADR-0047 point 3): every `instant` settlement request
 * joins the registrant's cart as a line instead of placing an order — the
 * registration still exists and still holds its quota, only where the money
 * settles changes. `invoice` settlements keep the direct order — since
 * ADR-0091 that is a type whose only payment method is invoice; a type that
 * lists invoice beside other methods requests `instant` and its line carries
 * the list. A request
 * whose brand no longer resolves (it cannot happen for a real submission)
 * keeps the direct order too, so this listener never throws on a stale
 * payload. `Platform`'s `Brand` is the allowed cross-module primitive
 * (`ArchitectureTest`'s allow-list), used only for that existence check.
 *
 * Core module (never gated) — no `ShortCircuitsInactiveModule`.
 */
final class CreateOrderOnSettlementRequested
{
    private const string SETTLEMENT_INSTANT = 'instant';

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
    ) {}

    public function handle(RegistrationSettlementRequested $event): void
    {
        $system = $this->dispatcher->as(Actor::system('commerce:settlement-requested'));
        $brand = Brand::query()->find($event->brandId);

        if ($event->settlement === self::SETTLEMENT_INSTANT && $brand !== null) {
            $system->dispatch(
                PlaceRegistrationLineInCart::class,
                brandId: $event->brandId,
                registrantUserId: $event->registrantUserId,
                registrationId: $event->registrationId,
                requestKey: $event->requestKey,
                lines: $event->lines,
                // #218: the window travels with the request only when
                // Registration says it must be honoured — null means "not
                // window-bound". The Action refuses a closed one and
                // snapshots an open one onto the line for audit; the
                // checkout does not re-check it, and nothing renders it.
                saleStartsAt: $event->saleStartsAt,
                saleEndsAt: $event->saleEndsAt,
                // ADR-0066 D-CPL-06: carried, never read. The bag rides to
                // the cart line and from there to the order line at
                // checkout, so the confirmation step can resolve the texts
                // bound to what is actually being bought.
                bindingContext: $event->bindingContext,
                // ADR-0081: only a "Pay now" re-request is held to one
                // payable; an amendment's delta is its own charge.
                payAgain: $event->payAgain,
                // ADR-0091 point 5, D-COM-39: the type's payment methods,
                // its default and its terms, snapshotted on the line —
                // Commerce never reads the type. Null is no narrowing.
                paymentMethods: $event->paymentMethods,
                defaultPaymentMethod: $event->defaultPaymentMethod,
                termsDays: $event->termsDays,
            );

            return;
        }

        $system->dispatch(
            PlaceOrderFromSettlementRequest::class,
            registrationId: $event->registrationId,
            brandId: $event->brandId,
            settlement: $event->settlement,
            billingParty: $event->billingParty,
            lines: $event->lines,
            priceDisplay: $event->priceDisplay,
            termsDays: $event->termsDays,
            requestKey: $event->requestKey,
            payerUserId: $event->registrantUserId,
            bindingContext: $event->bindingContext,
            payAgain: $event->payAgain,
        );
    }
}
