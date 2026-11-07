<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Konventix\Commerce\Data\CommerceOrderDetailData;
use Konventix\Commerce\Data\CommerceOrderListData;
use Konventix\Commerce\Data\CommerceOverdueOrderData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Orders\OrderConsoleFigures;
use Konventix\Commerce\Orders\OrderDetailReader;
use Konventix\Commerce\Queries\OrderPaymentsQuery;
use Konventix\Commerce\Queries\OrdersAwaitingSettlementQuery;
use Konventix\Commerce\Queries\OrdersQuery;
use Konventix\Commerce\Queries\OverdueBankTransferOrdersQuery;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;

/**
 * A brand's orders through the token API (#744): the console's
 * `OrderAdminController` reads over the same Queries (`OrdersQuery`,
 * `OrdersAwaitingSettlementQuery`, `OverdueBankTransferOrdersQuery`) and the
 * shared `Orders\OrderDetailReader`. An order is found inside the path's
 * brand, so another brand's order is a 404. Orders name who pays, so every
 * read here is a personal-data read.
 *
 * The writes on an order are `OrderActionApiController`'s.
 */
final class OrderApiController
{
    public const string VIEW_AWAITING_SETTLEMENT = 'awaiting-settlement';

    public const string VIEW_ABANDONED = 'abandoned';

    /**
     * Without `status` or `view` an abandoned checkout is left out, as in the
     * console (D-CHK-05, #649): it was never an order.
     */
    #[Endpoint(
        summary: 'List the orders of the brand, newest first',
        errors: ['validation_failed'],
        query: ['status' => 'string', 'event' => 'string', 'view' => 'string', 'provider' => 'string', 'limit' => 'int', 'cursor' => 'string'],
    )]
    #[Returns(list: true, data: CommerceOrderListData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'event' => ['nullable', 'ulid'],
            // `awaiting-settlement`: pending transfers and door payments, oldest due day first in the console; `abandoned`: abandoned checkouts.
            'view' => ['nullable', Rule::in([self::VIEW_AWAITING_SETTLEMENT, self::VIEW_ABANDONED])],
            'provider' => ['nullable', Rule::in(ProviderLabels::deferredProviders())],
        ]);
        $brandIds = [$this->brandId($request)];
        $view = $filters['view'] ?? null;
        $status = $filters['status'] ?? null;

        $rows = $view === self::VIEW_AWAITING_SETTLEMENT
            ? $dispatcher->query(OrdersAwaitingSettlementQuery::class, $brandIds, $filters['provider'] ?? null)
            : $dispatcher->query(OrdersQuery::class, $brandIds);

        $page = $rows
            ->when($status !== null, fn (Builder $query) => $query->where('orders.status', $status))
            ->when($status === null && $view === self::VIEW_ABANDONED, fn (Builder $query) => $query->where('orders.status', OrderStatus::Abandoned))
            ->when($status === null && $view === null, fn (Builder $query) => $query->where('orders.status', '!=', OrderStatus::Abandoned))
            ->when(isset($filters['event']), fn (Builder $query) => $query->where('orders.event_id', $filters['event']))
            ->orderByDesc('orders.created_at')
            ->orderByDesc('orders.id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        $providers = OrderConsoleFigures::providerByOrder($dispatcher->query(OrderPaymentsQuery::class, $brandIds), array_map(fn (Order $order): string => (string) $order->getKey(), $page->items()));

        return ListEnvelope::from($page, fn (Order $order): array => CommerceOrderListData::ofOrder($order, $providers->get($order->getKey()))->toArray());
    }

    #[Endpoint(summary: 'One order end to end: lines, invoice, payments, reversals, unapplied money and credit notes')]
    #[Returns(data: CommerceOrderDetailData::class)]
    public function show(Request $request, string $order, ActionDispatcher $dispatcher, OrderDetailReader $reader): JsonResponse
    {
        $brand = $this->brand($request);

        return response()->json(['data' => $reader->read($dispatcher, $this->order($request, $dispatcher, $order), [(string) $brand->getKey()], $brand->name)->toArray()]);
    }

    /** The orders "cancel all overdue bank transfers" would cancel (#359); the run itself is not on the API. */
    #[Endpoint(summary: 'List the bank-transfer orders past their due day', query: ['limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: CommerceOverdueOrderData::class)]
    public function overdue(Request $request, ActionDispatcher $dispatcher, PaymentWindow $window): JsonResponse
    {
        $page = $dispatcher->query(OverdueBankTransferOrdersQuery::class, [$this->brandId($request)])
            ->orderBy('orders.settlement_due_on')
            ->orderBy('orders.id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));
        $today = $window->brandToday($this->brandId($request));

        return ListEnvelope::from($page, fn (Order $order): array => CommerceOverdueOrderData::ofOrder($order, $today)->toArray());
    }

    private function order(Request $request, ActionDispatcher $dispatcher, string $id): Order
    {
        abort_unless(Str::isUlid($id), 404);

        /** @var Order $order */
        $order = $dispatcher->query(OrdersQuery::class, [$this->brandId($request)])->whereKey($id)->firstOrFail();

        return $order;
    }

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return $brand;
    }

    private function brandId(Request $request): string
    {
        return (string) $this->brand($request)->getKey();
    }
}
