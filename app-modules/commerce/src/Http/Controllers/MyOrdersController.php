<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Data\MyOrderData;
use Konventix\Commerce\Data\MyOrderDetailData;
use Konventix\Commerce\Documents\GiroCodeImage;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Fulfillment\DescribeFulfillment;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\MyCreditNotesQuery;
use Konventix\Commerce\Queries\MyInvoicesQuery;
use Konventix\Commerce\Queries\MyOrderPaymentsQuery;
use Konventix\Commerce\Queries\MyOrderQuery;
use Konventix\Commerce\Queries\MyOrdersQuery;
use Konventix\Commerce\Settlement\PayLink;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Analytics\AnalyticsGoals;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The payer's own orders (ADR-0044) — reached from the account menu.
 *
 * Authorization is ownership, and since the ADR-0015 conversion it is the
 * Queries': `MyOrdersQuery` and the document Queries behind it return only
 * rows whose order's `payer_user_id` is the reader, under the ordinary brand
 * scope, so an order placed with another brand is not on this host's list.
 *
 * `show()` is one order on its own page (bugfix round 2026-09-21, Task 3):
 * the return URL every hosted checkout is handed since then — the cart
 * used to be, and a cart is `checked_out` by the time the payer comes
 * back, so the landing read "Your cart is empty". Same ownership rule,
 * applied per order the way the pay pages apply it (#185): 404 for everyone
 * but the payer, so a stranger holding an id from a mail or a browser
 * history learns nothing.
 */
final class MyOrdersController
{
    private const string VIEW_ABANDONED = 'abandoned';

    public function __construct(
        private readonly PayLink $payLink,
        private readonly SettlementInstructions $instructions,
        private readonly GiroCodeImage $giroCodes,
        private readonly PaymentWindow $paymentWindow,
    ) {}

    public function index(Request $request, ActionDispatcher $dispatcher): Response
    {
        // D-CHK-05 (#649): a checkout the payer abandoned is not an order of
        // theirs, so the list leaves it out unless they ask for it
        // (`?view=abandoned`); the order's own page still answers.
        $showAbandoned = $request->string('view')->toString() === self::VIEW_ABANDONED;

        $orders = $dispatcher->query(MyOrdersQuery::class)
            ->when(
                $showAbandoned,
                fn ($query) => $query->where('status', OrderStatus::Abandoned),
                fn ($query) => $query->where('status', '!=', OrderStatus::Abandoned),
            )
            ->with('lines')
            ->latest('created_at')
            ->get();

        $abandonedCount = $showAbandoned
            ? $orders->count()
            : $dispatcher->query(MyOrdersQuery::class)->where('status', OrderStatus::Abandoned)->count();

        // One lookup for the page: the newest invoice per order.
        $invoices = $dispatcher->query(MyInvoicesQuery::class)
            ->whereIn('order_id', $orders->pluck('id'))
            ->orderByDesc('issued_on')
            ->get()
            ->unique('order_id')
            ->keyBy('order_id');

        // One lookup for every credit note issued against any of these
        // orders (ADR-0048 point 2) — grouped per order, oldest first, the
        // way `MyCreditNoteData::ofCreditNote()` expects to list them.
        $creditNotes = $dispatcher->query(MyCreditNotesQuery::class)
            ->whereIn('order_id', $orders->pluck('id'))
            ->orderBy('issued_on')
            ->get()
            ->groupBy('order_id');

        return Inertia::render('commerce/my/Index', [
            'orders' => MyOrderData::ofOrders($orders, $invoices, $creditNotes),
            'showingAbandoned' => $showAbandoned,
            'abandonedCount' => $abandonedCount,
        ]);
    }

    public function show(ActionDispatcher $dispatcher, string $order): Response
    {
        // The ULID addresses the order; the Query authorizes it (#185). A
        // null `payer_user_id` — a manual booking, or an order placed before
        // ADR-0044 — belongs to nobody and refuses everyone.
        /** @var Order|null $model */
        $model = $dispatcher->query(MyOrderQuery::class, $order)->first();

        abort_if($model === null, 404);

        $invoice = $dispatcher->query(MyInvoicesQuery::class)
            ->where('order_id', $model->getKey())
            ->orderByDesc('issued_on')
            ->first();

        /** @var list<CreditNote> $creditNotes */
        $creditNotes = $dispatcher->query(MyCreditNotesQuery::class)
            ->where('order_id', $model->getKey())
            ->orderBy('issued_on')
            ->get()
            ->all();

        // The latest attempt, whatever its state: a page reached from the
        // provider's return URL has to tell "still pending" from "failed"
        // from "nothing tried yet", and only the newest row says which.
        $latestPayment = $dispatcher->query(MyOrderPaymentsQuery::class, $model)
            ->latest('created_at')
            ->first();

        // #359: what settled a paid order, named for the buyer. A succeeded
        // row on a cancelled (or abandoned, D-CHK-01) order is unapplied
        // money, not a settlement.
        $settledPayment = $model->status->isCalledOff()
            ? null
            : $dispatcher->query(MyOrderPaymentsQuery::class, $model)
                ->where('status', PaymentStatus::Succeeded)
                ->latest('received_at')
                ->first();

        // ADR-0071 / spec §5: an order waiting for a transfer or a door
        // payment says how to pay it — the page every deferred `start`
        // lands on. Only the two instruction Data objects reach the page,
        // never the settlement row.
        $deferred = $model->pendingDeferredPayment();
        $bankTransfer = $deferred === null ? null : $this->instructions->bankTransferFor($model);
        $giroCode = $bankTransfer === null ? null : $this->instructions->giroCodeFor($bankTransfer);

        // #90 (D-ANA-02): an order that turned paid inside this visitor's own
        // checkout counts as a purchase, once per order (a no-op where
        // analytics is off).
        if ($model->status === OrderStatus::Paid && $model->paid_at !== null) {
            app(AnalyticsGoals::class)->purchaseCompleted((string) $model->getKey(), $model->paid_at->getTimestamp(), (string) $model->total_gross, $model->currency);
        }

        return Inertia::render('commerce/my/Show', [
            'order' => MyOrderDetailData::ofOrder(
                $model,
                $invoice,
                $creditNotes,
                $latestPayment,
                $this->payLink->repayDueOnFor($model),
                awaitingSettlementVia: $deferred?->provider,
                bankTransfer: $bankTransfer,
                giroCodeSvg: $giroCode === null ? null : $this->giroCodes->svg($giroCode),
                onSite: $deferred === null ? null : $this->instructions->onSiteFor($model),
                settlementOverdue: $deferred !== null && $this->paymentWindow->dueDayHasPassed($model),
                settledPayment: $settledPayment,
                // F5b (ADR-0087): the pickup point or address, as it is now.
                fulfillment: app(DescribeFulfillment::class)->forOrder($model),
                // F5c (ADR-0087 point 5): and, once it is paid, its pickup code.
                pickup: app(DescribeFulfillment::class)->pickupFor($model),
            )->toArray(),
        ]);
    }
}
