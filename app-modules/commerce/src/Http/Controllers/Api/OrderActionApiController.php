<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\AddBillingAddressToOrder;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Actions\ExtendSettlementDeadline;
use Konventix\Commerce\Actions\RemindDeferredPayment;
use Konventix\Commerce\Actions\ReturnOrderStock;
use Konventix\Commerce\Data\AddOrderBillingAddressData;
use Konventix\Commerce\Data\BookPaymentData;
use Konventix\Commerce\Data\CommerceOrderStateData;
use Konventix\Commerce\Data\StockReleaseRequestData;
use Konventix\Commerce\Exceptions\InvalidSettlementDeadlineException;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\OrdersToBookQuery;
use Konventix\Commerce\Queries\OrdersToInvoiceQuery;
use Konventix\Commerce\Queries\OrdersToRefundQuery;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;
use Konventix\Platform\Money\MoneyLimitExceeded;
use Konventix\Platform\Money\MoneyMovementUnclear;

/**
 * The writes on an order through the token API (#744): the console's
 * `OrderAdminController` actions over the same Queries and Actions. Each finds
 * its order through the Query that carries the write's own capability inside the
 * path's brand, so a token without it is told 403 before any 404, and another
 * brand's order is a 404.
 *
 * A state change is a colon on the resource (D-V1-01). All of it is API only and
 * none of it runs dry: booking and cancelling announce events, a reminder mails
 * the buyer, a billing address may issue an invoice. A refusal of the Action
 * (`OrderRefusedException`) is a 422 on `order`, as in the console; any other
 * failure is a 500 without its text (#744). Booking counts the order's gross against
 * the token's money limit inside the Action (#743); the refund is `OrderRefundApiController`'s.
 *
 * Not here, on purpose: the bulk cancel of overdue transfers and the cancel of a
 * reversed order (their Actions stay closed to tokens), credit notes and the
 * `Record*` Actions.
 */
final class OrderActionApiController
{
    use ResolvesApiActor;

    #[Endpoint(
        summary: 'Book a payment that arrived outside the platform (transfer, cash, card terminal); counts against the token\'s money limit',
        errors: ['validation_failed', 'money_limit_exceeded', 'money_movement_unclear'],
        request: BookPaymentData::class,
    )]
    #[Returns(data: CommerceOrderStateData::class)]
    public function bookPayment(Request $request, string $order, ActionDispatcher $dispatcher, PaymentWindow $window): JsonResponse
    {
        $model = $this->order($request, $dispatcher, OrdersToBookQuery::class, $order);
        $data = BookPaymentData::validateAndCreate($request->all());

        $receivedAt = $window->receivedAtOn($model->brand_id, $data->receivedOn);

        if ($receivedAt === null) {
            throw ValidationException::withMessages(['receivedOn' => __('Enter a date that is not in the future.')]);
        }

        try {
            $dispatcher->dispatch(BookPayment::class, $model, $data->method, $data->amount, $receivedAt, $data->reference, $data->note);
        } catch (MoneyLimitExceeded|MoneyMovementUnclear $e) {
            // The token's limit is a 403 of its own (`money_limit_exceeded`), not a refusal of the booking.
            throw $e;
        } catch (OrderRefusedException $e) {
            // The Action's own refusal, with the member it belongs to where it has one. Anything else is no
            // "invalid input": it takes the ordinary 500 path with no raw text (#744).
            throw ValidationException::withMessages([$e->field ?? 'order' => $e->getMessage()]);
        }

        return $this->state($model);
    }

    #[Endpoint(summary: 'Complete the billing party of an order; a paid order gets its invoice now', errors: ['validation_failed'], request: AddOrderBillingAddressData::class)]
    #[Returns(data: CommerceOrderStateData::class)]
    public function addBillingAddress(Request $request, string $order, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->order($request, $dispatcher, OrdersToInvoiceQuery::class, $order);
        $data = AddOrderBillingAddressData::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(AddBillingAddressToOrder::class, $model, $data);
        } catch (OrderRefusedException $e) {
            throw ValidationException::withMessages(['billing' => $e->getMessage()]);
        }

        return $this->state($model);
    }

    #[Endpoint(summary: 'Give up an unpaid bank-transfer or door-payment order; its coupon uses come back', errors: ['validation_failed'])]
    #[Returns(data: CommerceOrderStateData::class)]
    public function cancelUnpaid(Request $request, string $order, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->order($request, $dispatcher, OrdersToBookQuery::class, $order);

        try {
            $dispatcher->dispatch(CancelUnpaidOrder::class, $model, $this->actorUserId());
        } catch (OrderRefusedException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        return $this->state($model);
    }

    #[Endpoint(
        summary: 'Put product lines of a cancelled or refunded order back into stock, or say the rest was handed out',
        errors: ['validation_failed'],
        request: StockReleaseRequestData::class,
    )]
    #[Returns(data: CommerceOrderStateData::class)]
    public function returnStock(Request $request, string $order, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->order($request, $dispatcher, OrdersToRefundQuery::class, $order);
        $data = StockReleaseRequestData::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(ReturnOrderStock::class, $model, $data->selection(), $data->handedOut === true, $this->actorUserId());
        } catch (OrderRefusedException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        return $this->state($model);
    }

    #[Endpoint(summary: 'Mail the payer a payment reminder, at most once per day', errors: ['validation_failed'])]
    #[Returns(data: CommerceOrderStateData::class)]
    public function remind(Request $request, string $order, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->order($request, $dispatcher, OrdersToBookQuery::class, $order);

        try {
            $dispatcher->dispatch(RemindDeferredPayment::class, $model);
        } catch (OrderRefusedException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        return $this->state($model);
    }

    #[Endpoint(summary: 'Move the transfer due day of an order to today or later', errors: ['validation_failed'], requestShape: ['dueOn' => 'string'])]
    #[Returns(data: CommerceOrderStateData::class)]
    public function extendDeadline(Request $request, string $order, ActionDispatcher $dispatcher): JsonResponse
    {
        $validated = $request->validate(['dueOn' => ['required', 'string', 'date_format:Y-m-d']]);
        $model = $this->order($request, $dispatcher, OrdersToBookQuery::class, $order);

        try {
            $dispatcher->dispatch(ExtendSettlementDeadline::class, $model, $validated['dueOn']);
        } catch (InvalidSettlementDeadlineException $e) {
            throw ValidationException::withMessages(['dueOn' => $e->getMessage()]);
        } catch (OrderRefusedException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        return $this->state($model);
    }

    /**
     * @param  class-string<Query<Order>>  $query  the Query carrying the write's capability
     */
    private function order(Request $request, ActionDispatcher $dispatcher, string $query, string $id): Order
    {
        abort_unless(Str::isUlid($id), 404);

        /** @var Order $order */
        $order = $dispatcher->query($query, [(string) $request->attributes->get('brand')->getKey()])->whereKey($id)->firstOrFail();

        return $order;
    }

    private function state(Order $order): JsonResponse
    {
        return response()->json(['data' => CommerceOrderStateData::ofOrder($order->refresh())->toArray()]);
    }
}
