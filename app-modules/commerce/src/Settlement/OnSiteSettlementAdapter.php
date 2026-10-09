<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Actions\StartDeferredSettlement;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Concerns\SettlesDeferredPaymentByBooking;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;

/**
 * Pay at the entrance (Abendkasse, Vor-Abendkasse), ADR-0071: the order
 * holds quota and a seat, no ticket exists until the door books the money
 * (#360). No due day — the event is the deadline, and nothing cancels the
 * order but a person.
 */
final class OnSiteSettlementAdapter implements ProvidesDeferredSettlement, SettlementAdapter
{
    use SettlesDeferredPaymentByBooking;

    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function startSettlement(SettlementAccount $account, Order $order): CheckoutRedirect
    {
        /** @var Payment $payment */
        $payment = $this->dispatcher
            ->as(app(ActorContext::class)->current() ?? Actor::system('commerce:deferred-start'))
            ->dispatch(StartDeferredSettlement::class, $account, $order, null);

        return new CheckoutRedirect(
            paymentId: $payment->id,
            url: route('commerce.mine.show', ['order' => $order->getKey()]),
        );
    }

    public function defaultCheckoutLabel(): string
    {
        return __('Pay at the entrance');
    }

    protected function deferredProvider(): string
    {
        return SettlementAccount::PROVIDER_ON_SITE;
    }
}
