<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\AddBillingAddressToOrder;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\CancelOverdueBankTransferOrders;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Actions\ExtendSettlementDeadline;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Actions\RemindDeferredPayment;
use Konventix\Commerce\Actions\ReturnOrderStock;
use Konventix\Commerce\Coupons\OrderDiscounts;
use Konventix\Commerce\Data\AddOrderBillingAddressData;
use Konventix\Commerce\Data\BookPaymentData;
use Konventix\Commerce\Data\OrderCreditLineData;
use Konventix\Commerce\Data\OrderReversalData;
use Konventix\Commerce\Data\RefundOrderData;
use Konventix\Commerce\Data\StockReleaseRequestData;
use Konventix\Commerce\Data\UnappliedPaymentData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Enums\ReversalKind;
use Konventix\Commerce\Enums\ReversalStatus;
use Konventix\Commerce\Exceptions\InvalidSettlementDeadlineException;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Exceptions\RefundEventRelayFailedException;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Orders\OrderConsoleFigures;
use Konventix\Commerce\Queries\OrderCreditedLinesQuery;
use Konventix\Commerce\Queries\OrderCreditNotesQuery;
use Konventix\Commerce\Queries\OrderInvoicesQuery;
use Konventix\Commerce\Queries\OrderLineDiscountsQuery;
use Konventix\Commerce\Queries\OrderLinesQuery;
use Konventix\Commerce\Queries\OrderPaymentsQuery;
use Konventix\Commerce\Queries\OrderReversalsQuery;
use Konventix\Commerce\Queries\OrdersAwaitingSettlementQuery;
use Konventix\Commerce\Queries\OrdersQuery;
use Konventix\Commerce\Queries\OrdersToBookQuery;
use Konventix\Commerce\Queries\OrdersToInvoiceQuery;
use Konventix\Commerce\Queries\OrdersToRefundQuery;
use Konventix\Commerce\Queries\OverdueBankTransferOrdersQuery;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Commerce\Tax\GermanVat;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use RuntimeException;

/**
 * Operator console: orders and their invoices (ADR-0029). Route middleware
 * already requires the admin host, auth and `platform.access-admin`;
 * per-operation capabilities are checked by the Queries and Actions it dispatches.
 *
 * Orders are brand-owned (ADR-0010); the admin host hardens `BrandScope` to
 * nothing (ADR-0029), so the index spans every brand through the explicit
 * `withoutBrandScope()` escape hatch deliberately.
 *
 * Dispatcher-only (ADR-0015, spec Part D): reads go through the Queries of
 * `Konventix\Commerce\Queries`, writes through `BookPayment`,
 * `AddBillingAddressToOrder`, `CancelOrderForUnpaidReversal` and `RefundOrder`,
 * whose capability and row rule the dispatcher checks. Each write finds its
 * order through the Query that carries the write's own capability, so the 403
 * comes first.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class OrderAdminController
{
    use HasDataTableQuery;

    private const string VIEW_AWAITING_SETTLEMENT = 'awaiting-settlement';

    /**
     * "Abgebrochene Checkouts" (D-CHK-05, #649): the orders that ended as an
     * abandoned checkout, which every other view of the list leaves out.
     */
    private const string VIEW_ABANDONED = 'abandoned';

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, PaymentWindow $window, UserDirectory $users): Response
    {
        $brandIds = $scope->brandIds();
        // The Query first: it is the capability check, so a person without
        // `ViewOrders` is told 403 before anything is read.
        $rows = $dispatcher->query(OrdersQuery::class, $brandIds);

        // #359: the awaiting-settlement view is a second view of the same
        // list (see below); its sort and provider filter are resolved first.
        $awaiting = $request->string('view')->toString() === self::VIEW_AWAITING_SETTLEMENT;

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort(
            $request,
            allowedSorts: ['created_at', 'status', 'total_gross', 'settlement_due_on'],
            default: $awaiting ? 'settlement_due_on' : 'created_at',
        );

        if (! $request->filled('sort')) {
            // Awaiting settlement reads oldest due day first: overdue on top.
            $sort['direction'] = $awaiting ? 'asc' : 'desc';
        }

        // The console's pick is this list's default, cleared per list with
        // `brand=all` (ADR-0029). No event filter: an order settles a
        // registration, and Commerce holds no registration data. `orders.event_id`
        // (#359, R3) links an order to its event where Commerce knows one;
        // the list narrows by it through `?event=` (no toolbar select).
        $brand = $this->resolveBrandFilter($request);

        // ADR-0057 point 8's "open reversals" list, and with it point 9's
        // unapplied money: one view rather than two, because both are the
        // same operator task — money the order and the bank disagree about.
        // A filter, not a tab: this list already speaks in toolbar selects.
        // #359 adds the awaiting-settlement view: pending bank-transfer and
        // on-site orders, overdue first, narrowed by `provider`.
        ['view' => $view, 'provider' => $provider] = $this->resolveFilters($request, [
            'view' => ['reversals', self::VIEW_AWAITING_SETTLEMENT, self::VIEW_ABANDONED],
            'provider' => ProviderLabels::deferredProviders(),
        ]);

        if ($view === self::VIEW_AWAITING_SETTLEMENT) {
            $rows = $dispatcher->query(OrdersAwaitingSettlementQuery::class, $brandIds, $provider);
        } else {
            $provider = null;
        }

        // #359 (P-e): `?event=<id>` narrows to the orders Commerce linked to
        // that event (`orders.event_id`); the Event dashboard's money card
        // links here. Not a toolbar select: the event arrives by link.
        $event = $request->filled('event') ? $request->string('event')->toString() : null;

        $orders = $rows
            // D-CHK-05 (#649): an abandoned checkout was never an order, so
            // the list leaves it out unless its own view is asked for. The
            // reversals view keeps it: money that arrived for one anyway is
            // unapplied money an operator has to act on (ADR-0057 point 9).
            ->when($view === self::VIEW_ABANDONED, fn ($query) => $query->where('orders.status', OrderStatus::Abandoned))
            ->when($view === null, fn ($query) => $query->where('orders.status', '!=', OrderStatus::Abandoned))
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            ->when($event !== null, fn ($query) => $query->where('orders.event_id', $event))
            ->when($view === 'reversals', fn ($query) => $query->where(
                fn ($inner) => $inner
                    ->whereIn('id', $this->openReversals($dispatcher->query(OrderReversalsQuery::class, $brandIds))->select('order_id'))
                    ->orWhereIn('id', $dispatcher->query(OrderPaymentsQuery::class, $brandIds)->unapplied()->select('order_id')),
            ))
            ->when($request->filled('search'), function ($query) use ($request, $dispatcher, $brandIds, $users, $scope): void {
                $search = $request->string('search')->trim()->toString();
                $term = '%'.$search.'%';
                // The payer found by name, username or e-mail, within the
                // reader's reach only (#486).
                $personIds = array_column($users->search($search, $scope->allBrandsAllowed() ? null : $brandIds, 50), 'id');

                $query->where(function ($inner) use ($term, $dispatcher, $brandIds, $personIds): void {
                    $inner->where('settles_id', 'ilike', $term)
                        ->orWhereIn('id', $dispatcher->query(OrderInvoicesQuery::class, $brandIds)
                            ->where('invoice_number', 'ilike', $term)
                            ->select('order_id'))
                        ->orWhere('billing_party->recipientName', 'ilike', $term)
                        ->orWhere('billing_party->organizationName', 'ilike', $term)
                        ->orWhere('billing_party->email', 'ilike', $term)
                        ->when($personIds !== [], fn ($people) => $people->orWhereIn('payer_user_id', $personIds));
                });
            })
            ->when(
                $sort['column'] === 'settlement_due_on',
                // Orders without a due day sink to the end either way.
                fn ($query) => $query->orderByRaw('settlement_due_on '.($sort['direction'] === 'desc' ? 'desc' : 'asc').' nulls last')->orderBy('created_at'),
                fn ($query) => $query->orderBy($sort['column'], $sort['direction']),
            )
            ->paginate($perPage)
            ->withQueryString();

        $orderIds = $orders->getCollection()->pluck('id');

        $invoices = $dispatcher->query(OrderInvoicesQuery::class, $brandIds)
            ->whereIn('order_id', $orderIds)
            ->get()
            ->keyBy('order_id');

        $providerByOrder = $this->providersByOrder($dispatcher->query(OrderPaymentsQuery::class, $brandIds), $orderIds);
        $methodByOrder = OrderConsoleFigures::methodByOrder($dispatcher->query(OrderPaymentsQuery::class, $brandIds), $orderIds);

        // Read for every view, not only the reversals one: a reversed order
        // has to name its deadline wherever it is listed (ADR-0057 point 3).
        // Both are keyed by order so the rows stay two queries rather than
        // two per row.
        $reversalsByOrder = $this->openReversals($dispatcher->query(OrderReversalsQuery::class, $brandIds))
            ->whereIn('order_id', $orderIds)
            ->orderByDesc('occurred_at')
            ->get()
            ->groupBy('order_id');

        $unappliedByOrder = $dispatcher->query(OrderPaymentsQuery::class, $brandIds)
            ->unapplied()
            ->whereIn('order_id', $orderIds)
            ->orderByDesc('received_at')
            ->get()
            ->unique('order_id')
            ->keyBy('order_id');

        // The booking dialog's default received day, per brand (#359).
        $todayByBrand = [];

        // The awaiting-settlement view's extra figures: the pending deferred
        // row's provider, and who owes the order (#359).
        $pendingProviderByOrder = [];
        $payerNames = [];

        if ($view === self::VIEW_AWAITING_SETTLEMENT) {
            $pendingProviderByOrder = $dispatcher->query(OrderPaymentsQuery::class, $brandIds)
                ->whereIn('order_id', $orderIds)
                ->where('status', PaymentStatus::Pending->value)
                ->whereIn('provider', ProviderLabels::deferredProviders())
                ->orderBy('created_at')
                ->pluck('provider', 'order_id')
                ->all();

            $payerNames = $users->namesFor(
                array_values(array_unique(array_filter(array_map(
                    fn (Order $order): ?string => $order->payer_user_id,
                    $orders->items(),
                )))),
                $brandIds,
            );
        }

        return Inertia::render('admin/orders/Index', [
            'orders' => $orders->through(function (Order $order) use ($invoices, $providerByOrder, $methodByOrder, $reversalsByOrder, $unappliedByOrder, $window, &$todayByBrand, $pendingProviderByOrder, $payerNames): array {
                /** @var Invoice|null $invoice */
                $invoice = $invoices->get($order->id);

                /** @var Payment|null $unapplied */
                $unapplied = $unappliedByOrder->get($order->id);

                $today = $todayByBrand[$order->brand_id] ??= $window->brandToday($order->brand_id);
                $pendingProvider = $pendingProviderByOrder[$order->id] ?? null;
                $dueOn = $order->settlement_due_on?->toDateString();

                return [
                    'id' => $order->getKey(),
                    'reference' => SettlementInstructions::orderReference($order),
                    'payerName' => $payerNames[$order->payer_user_id]['name'] ?? $order->billing_party?->displayName(),
                    // The awaiting-settlement view (#359): the due day as a
                    // calendar date and whole days past it in the brand's own
                    // calendar (0 when not overdue); empty elsewhere.
                    'pendingProvider' => $pendingProvider,
                    'pendingProviderLabel' => $pendingProvider === null ? null : ProviderLabels::labelFor($pendingProvider),
                    'settlementDueOn' => $dueOn,
                    // #359: when the payer was last reminded (ISO instant).
                    'remindedAt' => $order->settlement_reminded_at?->toIso8601String(),
                    'daysOverdue' => $pendingProvider === null || $dueOn === null || $dueOn >= $today
                        ? 0
                        : (int) Carbon::parse($dueOn)->diffInDays(Carbon::parse($today)),
                    'settlesType' => $order->settles_type,
                    'settlesId' => $order->settles_id,
                    'eventId' => $order->event_id,
                    'status' => $order->status->value,
                    'currency' => $order->currency,
                    'totalNet' => $order->total_net,
                    'totalGross' => $order->total_gross,
                    'taxTreatment' => $order->tax_treatment->value,
                    'provider' => $providerByOrder[$order->id] ?? null,
                    'providerLabel' => isset($providerByOrder[$order->id]) ? ProviderLabels::labelFor($providerByOrder[$order->id]) : null,
                    // #359: the booked method (cash, card terminal, ...); never
                    // taken from an unapplied row on a cancelled order.
                    'method' => ($methodByOrder[$order->id] ?? null)?->value,
                    'methodLabel' => ($methodByOrder[$order->id] ?? null)?->label(),
                    'reversals' => $reversalsByOrder->get($order->id, collect())
                        ->map(fn (PaymentReversal $reversal): array => OrderReversalData::ofReversal($reversal)->toArray())
                        ->values()
                        ->all(),
                    'unappliedPayment' => $unapplied === null
                        ? null
                        : UnappliedPaymentData::ofPayment($unapplied)->toArray(),
                    // ISO instants, formatted in the reader's own zone by
                    // `formatDateTime()` (#208, #238): the console printed
                    // UTC to everyone before this.
                    'paidAt' => $order->paid_at?->toIso8601String(),
                    'createdAt' => $order->created_at?->toIso8601String(),
                    // #295: a sale copied in from Eventula, so the list can
                    // badge it; null for every order this instance sold.
                    'legacySource' => $order->legacy_source,
                    'brandToday' => $today,
                    'invoice' => $invoice === null ? null : [
                        'id' => $invoice->getKey(),
                        'number' => $invoice->invoice_number,
                        'dueOn' => $invoice->due_on->toDateString(),
                        'documentReady' => $invoice->document_path !== null,
                    ],
                ];
            }),
            'canDownloadDocuments' => $this->canDownloadDocuments($request),
            // #359: the row actions and the bulk button of the awaiting view.
            'canManageUnpaid' => $dispatcher->can(CancelOverdueBankTransferOrders::class, $brandIds),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand, 'view' => $view, 'provider' => $provider, 'event' => $event]),
        ]);
    }

    /**
     * Whether the invoice and credit-note PDFs may be offered (#435): their
     * download controllers read `InvoicesQuery` / `CreditNotesQuery`, both on
     * `ViewInvoices`, which a person who may see the order (`ViewOrders`)
     * does not necessarily hold. A Query has no `can()` on the dispatcher, so
     * the capability is asked of the actor directly.
     */
    private function canDownloadDocuments(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && Actor::fromPrincipal($user)->can(Permission::ViewInvoices);
    }

    /**
     * One order end to end: lines, invoice, payment attempts and credit
     * notes. Every related read is its own Query, scoped to the console's brands.
     */
    public function show(Request $request, string $order, ActionDispatcher $dispatcher, ConsoleScope $scope, PaymentWindow $window): Response
    {
        $brandIds = $scope->brandIds();

        /** @var Order $model */
        $model = $dispatcher->query(OrdersQuery::class, $brandIds)->findOrFail($order);

        /** @var Invoice|null $invoice */
        $invoice = $dispatcher->query(OrderInvoicesQuery::class, $brandIds)->where('order_id', $model->getKey())->first();

        $provider = $this->providersByOrder($dispatcher->query(OrderPaymentsQuery::class, $brandIds), [$model->getKey()])->get($model->getKey());
        $method = OrderConsoleFigures::methodByOrder($dispatcher->query(OrderPaymentsQuery::class, $brandIds), [$model->getKey()])->get($model->getKey());

        // ADR-0057 point 9 / #6: a succeeded payment on an order that is not
        // paid. What to do about it is the operator's decision, so the page
        // states the fact and offers no button.
        /** @var Payment|null $unapplied */
        $unapplied = $dispatcher->query(OrderPaymentsQuery::class, $brandIds)
            ->unapplied()
            ->where('order_id', $model->getKey())
            ->orderByDesc('received_at')
            ->first();

        $lines = $dispatcher->query(OrderLinesQuery::class, $brandIds)
            ->where('order_id', $model->getKey())
            ->orderBy('position')
            ->get();

        $creditedQuantities = $this->creditedQuantities(
            $dispatcher,
            $brandIds,
            $model->brand_id,
            array_values($lines->map(fn (OrderLine $line): string => (string) $line->getKey())->all()),
        );

        // The variants whose goods were sold with a deposit line (D-COM-26;
        // `OrderLine::KIND_DEPOSIT`, spelled out here because a controller
        // does not reach a model's members, ADR-0015).
        $depositRefs = array_values($lines
            ->where('settles_kind', 'deposit')
            ->pluck('settles_ref')
            ->all());

        // Spec §9: each line's coupon allowances and codes.
        $discounts = OrderDiscounts::ofRows($dispatcher->query(OrderLineDiscountsQuery::class, $brandIds)
            ->whereIn('order_line_discounts.order_line_id', $lines->modelKeys())
            ->get());

        return Inertia::render('admin/orders/Show', [
            'canDownloadDocuments' => $this->canDownloadDocuments($request),
            // #442: the button follows the Action's own answer for this row.
            'canCancelUnpaid' => CancelUnpaidOrder::isCancellable($model)
                && $dispatcher->can(CancelUnpaidOrder::class, $model),
            // #359: the reminder button follows the Action's own answer; a
            // reminder already sent today is shown as such, not offered.
            'canRemind' => RemindDeferredPayment::isRemindable($model)
                && $dispatcher->can(RemindDeferredPayment::class, $model),
            'canExtendDeadline' => $model->status === OrderStatus::Pending
                && ! $model->isLegacy()
                && $model->awaitsBankTransfer()
                && $dispatcher->can(ExtendSettlementDeadline::class, $model),
            'order' => [
                'id' => $model->getKey(),
                'brand' => $scope->brandNames()[$model->brand_id] ?? $model->brand_id,
                'settlesType' => $model->settles_type,
                'settlesId' => $model->settles_id,
                'status' => $model->status->value,
                'currency' => $model->currency,
                'totalNet' => $model->total_net,
                'totalTax' => $model->total_tax,
                'totalGross' => $model->total_gross,
                'taxTreatment' => $model->tax_treatment->value,
                'provider' => $provider,
                'providerLabel' => $provider === null ? null : ProviderLabels::labelFor($provider),
                'method' => $method?->value,
                'methodLabel' => $method?->label(),
                // The booking dialog's default received day (#359).
                'brandToday' => $window->brandToday($model->brand_id),
                'settlementDueOn' => $model->settlement_due_on?->toDateString(),
                'remindedAt' => $model->settlement_reminded_at?->toIso8601String(),
                'paidAt' => $model->paid_at?->toIso8601String(),
                'createdAt' => $model->created_at?->toIso8601String(),
                // #295: where a sale copied in by hand was really settled,
                // and its key there — the page hides its money actions.
                // #190: the sweep's "stock not released" hint, if any.
                'stockNote' => $model->stock_note === null ? null : __('Stock not released - check handed-out items'),
                'legacy' => $model->isLegacy() ? [
                    'source' => $model->legacy_source,
                    'reference' => $model->legacy_reference,
                ] : null,
                // #4: whether §14 Abs. 4 UStG applies to this order at all
                // (`GermanVat::requiresBillingAddress()`) — the console
                // shows the retrofit form only where it could possibly be
                // needed, the same check `PlaceOrderFromCart` and
                // `IssueInvoiceOnOrderPaid` already make.
                'billingAddressRequired' => GermanVat::requiresBillingAddress($model->total_gross),
                'billingParty' => $model->billing_party === null ? null : [
                    'organizationName' => $model->billing_party->organizationName,
                    'recipientName' => $model->billing_party->recipientName,
                    'email' => $model->billing_party->email,
                    'addressLine' => $model->billing_party->addressLine,
                    'postalCode' => $model->billing_party->postalCode,
                    'city' => $model->billing_party->city,
                    'countryCode' => $model->billing_party->countryCode,
                    'vatId' => $model->billing_party->vatId,
                    'hasPostalAddress' => $model->billing_party->hasPostalAddress(),
                ],
            ],
            // Each line with what is left of it to credit (#7,
            // D-0.8.2-1) — the refund dialog's line picker reads the
            // remaining quantity off this, and it is a `Data` class with
            // `#[TypeScript]` rather than the inline array it used to be
            // (ADR-0009), because a page that offers to move money must
            // not be typed by hand.
            'lines' => $lines
                ->map(fn (OrderLine $line): array => OrderCreditLineData::ofLine(
                    $line,
                    $creditedQuantities[$line->getKey()] ?? 0,
                    $discounts->forLine((string) $line->getKey()),
                    // D-COM-26: a goods line sold with a deposit takes it along.
                    $line->settles_kind === 'product' && in_array($line->settles_ref, $depositRefs, true),
                )->toArray())
                ->values()
                ->all(),
            'invoice' => $invoice === null ? null : [
                'id' => $invoice->getKey(),
                'number' => $invoice->invoice_number,
                'issuedOn' => $invoice->issued_on->toDateString(),
                'dueOn' => $invoice->due_on->toDateString(),
                'totalGross' => $invoice->total_gross,
                'documentReady' => $invoice->document_path !== null,
                'billingParty' => [
                    'name' => $invoice->billing_party->displayName(),
                    'email' => $invoice->billing_party->email,
                    'city' => $invoice->billing_party->city,
                    'countryCode' => $invoice->billing_party->countryCode,
                    'vatId' => $invoice->billing_party->vatId,
                ],
            ],
            'payments' => $dispatcher->query(OrderPaymentsQuery::class, $brandIds)
                ->where('order_id', $model->getKey())
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (Payment $payment): array => [
                    'id' => $payment->getKey(),
                    'provider' => $payment->provider,
                    'providerLabel' => ProviderLabels::labelFor($payment->provider),
                    'methodLabel' => $payment->method?->label(),
                    'reference' => $payment->reference,
                    'status' => $payment->status->value,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'externalId' => $payment->external_id,
                    'failureReason' => $payment->failure_reason,
                    'receivedAt' => $payment->received_at?->toIso8601String(),
                    'failedAt' => $payment->failed_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            // ADR-0057 point 8. Every row the order has, withdrawn disputes
            // included: the console is where an operator reconstructs what
            // the provider did, and a won dispute is part of that story —
            // unlike the index list, which shows only what is still owed.
            'reversals' => $dispatcher->query(OrderReversalsQuery::class, $brandIds)
                ->where('order_id', $model->getKey())
                ->orderByDesc('occurred_at')
                ->get()
                ->map(fn (PaymentReversal $reversal): array => OrderReversalData::ofReversal($reversal)->toArray())
                ->values()
                ->all(),
            'unappliedPayment' => $unapplied === null
                ? null
                : UnappliedPaymentData::ofPayment($unapplied)->toArray(),
            'creditNotes' => $dispatcher->query(OrderCreditNotesQuery::class, $brandIds)
                ->where('order_id', $model->getKey())
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (CreditNote $note): array => [
                    'id' => $note->getKey(),
                    'number' => $note->credit_note_number,
                    'totalGross' => $note->total_gross,
                    'reasonCode' => $note->reason_code,
                    'issuedOn' => $note->issued_on->toDateString(),
                    // Mirrors the invoice card's documentReady, above.
                    'documentReady' => $note->document_path !== null,
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * The reversals an operator still has to act on (ADR-0057 point 8): a
     * dispute the provider has not decided, and every reversal that took
     * the money for good. A withdrawn one moved no money and is no task,
     * which is why the list is a status pair rather than "all rows".
     *
     * @param  Builder<PaymentReversal>  $reversals  `OrderReversalsQuery`'s builder
     * @return Builder<PaymentReversal>
     */
    private function openReversals(Builder $reversals): Builder
    {
        return $reversals
            ->whereIn('status', [ReversalStatus::Open->value, ReversalStatus::Final->value])
            // A refund the console itself made (#247) is a decision an
            // operator took, not money to act on: it carries the provider's
            // reference for reconciliation and belongs on the order page,
            // never in the "reversals & unapplied money" work list.
            ->where('kind', '!=', ReversalKind::Refund->value);
    }

    /**
     * Which provider settled each of these orders, keyed by order id (ADR-0046).
     *
     * @param  Builder<Payment>  $payments  `OrderPaymentsQuery`'s builder
     * @param  iterable<string>  $orderIds
     * @return Collection<string, string>
     */
    private function providersByOrder(Builder $payments, iterable $orderIds): Collection
    {
        return OrderConsoleFigures::providerByOrder($payments, $orderIds);
    }

    /**
     * What is already credited per order line (#7, D-0.8.2-1), pinned to the
     * order's own brand.
     *
     * @param  list<string>  $brandIds
     * @param  list<string>  $orderLineIds
     * @return array<string, int>
     */
    private function creditedQuantities(ActionDispatcher $dispatcher, array $brandIds, string $brandId, array $orderLineIds): array
    {
        return OrderConsoleFigures::creditedQuantities(
            $dispatcher->query(OrderCreditedLinesQuery::class, $brandIds),
            $brandId,
            $orderLineIds,
        );
    }

    /**
     * Book a payment — an organizer marking a bank transfer as received, or
     * money taken at the door (SPEC.md "Owns", #359): method, amount,
     * received day, reference and note. Deliberately a separate capability
     * from order viewing (ADR-0013).
     */
    public function bookPayment(
        string $order,
        BookPaymentData $data,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
        PaymentWindow $window,
    ): RedirectResponse {
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToBookQuery::class, $scope->brandIds())->findOrFail($order);

        $wasCancelled = $model->status->isCalledOff();

        $receivedAt = $window->receivedAtOn($model->brand_id, $data->receivedOn);

        if ($receivedAt === null) {
            throw ValidationException::withMessages([
                'receivedOn' => __('Enter a date that is not in the future.'),
            ]);
        }

        // The Action's refusals — wrong status, another amount than the
        // order's, or settled outside this instance (#295) — become a form
        // error rather than a 500, the shape `cancelReversed()` uses.
        try {
            $dispatcher->dispatch(
                BookPayment::class,
                $model,
                $data->method,
                $data->amount,
                $receivedAt,
                $data->reference,
                $data->note,
            );
        } catch (RuntimeException $e) {
            $field = $e->getMessage() === __('The amount must equal the order total until partial payments exist.') ? 'amount' : 'order';

            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $wasCancelled
                ? __('Payment recorded. The order stays cancelled; decide about the money on the order page.')
                : __('Payment booked.'),
        ]);

        // Back to wherever the booking happened — index dialog or detail page.
        return back();
    }

    /**
     * The operator's retrofit for a paid cart order the small-amount
     * threshold caught with no address (#4, `IssueInvoiceOnOrderPaid`'s own
     * docblock): completes the billing party and, since an issued invoice
     * is immutable (ADR-0031), issues the Rechnung right here rather than
     * waiting for a replay of `OrderPaid` that will never come for an order
     * that has already settled. Gated on `IssueInvoices`, not
     * `ViewOrders`/`BookPayment`: submitting this form is what
     * actually produces the invoice for an already-paid order, the same
     * capability that names issuance everywhere else in this module.
     *
     * The Action's refusal of a legacy order (#295) is a `RuntimeException`
     * and becomes a form error on `billing` rather than a 500, the shape
     * `cancelReversed()` uses.
     */
    public function addBillingAddress(
        string $order,
        AddOrderBillingAddressData $data,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
    ): RedirectResponse {
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToInvoiceQuery::class, $scope->brandIds())->findOrFail($order);

        try {
            $dispatcher->dispatch(AddBillingAddressToOrder::class, $model, $data);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['billing' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Billing address saved.')]);

        return back();
    }

    /**
     * The operator's manual "cancel now" for a reversed order whose payment
     * never came back (ADR-0057 point 4): `commerce:cancel-unpaid-reversals`
     * does the same thing automatically once `repay_due_on` passes, this
     * lets the operator do it earlier. Same capability as booking a
     * payment — both are treasury actions on a reversed order.
     *
     * `CancelOrderForUnpaidReversal` does not re-guard a checked-in
     * admission the way the sweep does (its own docblock: "An operator who
     * cancels by hand has already made that judgement", the same principle
     * `RefundBlockedByCheckInException` states for the refund path —
     * cancellation is never blocked, only the money flow). This controller
     * adds no guard of its own; the Action's refusal — only a
     * `payment_reversed` order can be cancelled this way — becomes a form
     * error rather than a 500, the shape `CommentController::store` uses.
     */
    public function cancelReversed(string $order, Request $request, StockReleaseRequestData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToBookQuery::class, $scope->brandIds())->findOrFail($order);

        try {
            // #190: the lines ticked as "not handed out yet" go back to
            // stock; none ticked leaves the note on the order page.
            $dispatcher->dispatch(CancelOrderForUnpaidReversal::class, $model, (string) $request->user()->getAuthIdentifier(), $data->selection());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Order cancelled.')]);

        return back();
    }

    /**
     * "Return to stock" (#190): the operator puts the product lines of a
     * cancelled or refunded paid order back that were never handed out, or
     * says the rest was. Authorised like a refund; the Action's refusals
     * become a form error on `order`.
     */
    public function returnStock(string $order, Request $request, StockReleaseRequestData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToRefundQuery::class, $scope->brandIds())->findOrFail($order);

        try {
            $dispatcher->dispatch(ReturnOrderStock::class, $model, $data->selection(), $data->handedOut === true, (string) $request->user()->getAuthIdentifier());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stock updated.')]);

        return back();
    }

    /**
     * The operator gives up an unpaid transfer or door-payment order (#442),
     * which gives its reserved coupon uses back. Same capability as booking
     * the payment; a paid order or a hosted checkout is refused by the Action
     * and becomes a form error rather than a 500.
     */
    public function cancelUnpaid(string $order, Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToBookQuery::class, $scope->brandIds())->findOrFail($order);

        try {
            $dispatcher->dispatch(CancelUnpaidOrder::class, $model, (string) $request->user()->getAuthIdentifier());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Order cancelled.')]);

        return back();
    }

    /**
     * "Send reminder" (#359): the payment-reminder mail for a bank-transfer
     * order, at most once per calendar day in the brand's timezone. The
     * Action's refusals (already reminded today, not a pending transfer, no
     * address to write to) become a form error on `order`.
     */
    public function remindPayment(string $order, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToBookQuery::class, $scope->brandIds())->findOrFail($order);

        try {
            $dispatcher->dispatch(RemindDeferredPayment::class, $model);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Reminder sent.')]);

        return back();
    }

    /**
     * "Extend deadline" (#359): a new transfer due day, today or later in the
     * brand's calendar. No mail; refusals become form errors.
     */
    public function extendDeadline(string $order, Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $validated = $request->validate(['dueOn' => ['required', 'string', 'date_format:Y-m-d']]);

        /** @var Order $model */
        $model = $dispatcher->query(OrdersToBookQuery::class, $scope->brandIds())->findOrFail($order);

        try {
            $dispatcher->dispatch(ExtendSettlementDeadline::class, $model, $validated['dueOn']);
        } catch (InvalidSettlementDeadlineException $e) {
            throw ValidationException::withMessages(['dueOn' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deadline extended.')]);

        return back();
    }

    /**
     * The orders "Cancel all overdue bank transfers" would cancel, listed
     * before the operator confirms (#359). JSON for the dialog.
     */
    public function overdueBankTransfers(ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users, PaymentWindow $window): JsonResponse
    {
        $brandIds = $scope->brandIds();
        $orders = $dispatcher->query(OverdueBankTransferOrdersQuery::class, $brandIds)
            ->orderBy('settlement_due_on')
            ->orderBy('id')
            ->get();

        $names = $users->namesFor(
            array_values(array_unique(array_filter($orders->map(fn (Order $order): ?string => $order->payer_user_id)->all()))),
            $brandIds,
        );

        return response()->json([
            'orders' => $orders->map(fn (Order $order): array => [
                'id' => $order->getKey(),
                'reference' => SettlementInstructions::orderReference($order),
                'payerName' => $names[$order->payer_user_id]['name'] ?? $order->billing_party?->displayName(),
                'currency' => $order->currency,
                'totalGross' => $order->total_gross,
                'settlementDueOn' => $order->settlement_due_on?->toDateString(),
                'daysOverdue' => $order->settlement_due_on === null
                    ? 0
                    : (int) $order->settlement_due_on->copy()->startOfDay()->diffInDays(Carbon::parse($window->brandToday($order->brand_id))),
            ])->values()->all(),
        ]);
    }

    /**
     * "Cancel all overdue bank transfers" (#359): one `CancelUnpaidOrder` per
     * previewed order, each in its own transaction. The per-order result summary is
     * flashed for the dialog to show; the batch never stops at one failure.
     */
    public function cancelOverdue(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        // The orders the operator saw on the preview: nothing else is cancelled.
        $validated = $request->validate([
            'orderIds' => ['required', 'array'],
            'orderIds.*' => ['string'],
        ]);

        // The Query first: the 403 comes before anything is written.
        $dispatcher->query(OverdueBankTransferOrdersQuery::class, $scope->brandIds());

        $outcome = $dispatcher->dispatch(CancelOverdueBankTransferOrders::class, $scope->brandIds(), array_values($validated['orderIds']));

        Inertia::flash('bulkCancel', $outcome->toArray());

        return back();
    }

    /**
     * Send the money back for the whole order (#73, ADR-0037). Until now
     * `RefundOrder` was reachable only from tests and tinker; this is the
     * console surface the issue's first open item asks for.
     *
     * **Whole order, or the lines the operator picked** (D-0.8.2-1, #7).
     * There is still no amount field: a partial refund names lines and
     * quantities and the server computes what they come to, per line, at
     * each line's own snapshotted rate. That is the only shape that is
     * exact when an invoice mixes rates, and it is why `RefundOrderData`
     * refuses to grow an amount input.
     *
     * A selection that cannot be credited — a line already credited in
     * full, more units than were sold, a line from another order — is
     * refused before the provider is called and arrives here as a
     * `RuntimeException`, so the operator gets a 422 naming what is wrong
     * and nothing has moved. It is never clamped to what is left: a credit
     * note cannot be corrected afterwards (ADR-0031), so a document nobody
     * asked for is worse than a refusal.
     *
     * Its own capability, deliberately not `BookPayment`: taking
     * money in and giving it back are different decisions (ADR-0013,
     * SPEC.md "Capabilities").
     *
     * Every refusal the Action makes is a `RuntimeException` carrying the
     * reason — the ADR-0037 check-in guard, "only a paid order can be
     * refunded", and each adapter's "no refundable payment on this
     * account". They become a form error rather than a 500, the shape
     * `cancelReversed()` above uses: the operator is told what to do about
     * it (check the admission out, book the payment first), which is the
     * whole point of ADR-0037 refusing "explicitly and with a reason".
     *
     * The provider's own refusal used to escape as a 500 (#236): every SDK
     * raises from outside the `RuntimeException` hierarchy, and the operator
     * whose first refund half-failed pressed the button again and got
     * "charge has already been refunded" as a stack trace. Each adapter now
     * translates its SDK into `ProviderRefusedRefundException` (fix round 1,
     * review finding 5), so this reads the same for Stripe, Mollie and Unzer
     * and no SDK is named outside `src/Settlement/<provider>/`. It is caught
     * before the `RuntimeException` arm, because the answer is different: an
     * Action's refusal means nothing moved, while a provider error leaves
     * open whether the money went back — so the message carries the
     * provider's own words and asks for a reconciliation rather than a retry.
     * A rejected key reads as a settings problem instead (review nit 7).
     *
     * A failed *announcement* is the third case and the opposite of a
     * refusal (fix round 1, review NEW-1): `RelayRefundEvents` runs inline
     * under a `sync` queue, so its `RefundEventRelayFailedException` — also a
     * `RuntimeException` — used to land in the arm above and tell the
     * operator 422 about a refund that is recorded and whose money is gone,
     * skipping the audit row with it. The money has moved; the only honest
     * answer is that the refund stands and the follow-up needs looking at.
     * So: warning toast, redirect as success.
     *
     * The `commerce.order.refunded` audit entry is no longer written here
     * (#250). It belongs to `RefundOrder`, so that a refund from the
     * reconcile sweep or a console command is audited too; this method
     * passes the actor and nothing else.
     *
     * Recording the provider's existing refund automatically is deliberately
     * not attempted: no adapter's seam exposes a way to read a refund back,
     * and inventing a domain refund from an error string would be a document
     * (ADR-0031) built on a guess.
     */
    public function refund(
        string $order,
        Request $request,
        RefundOrderData $data,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
    ): RedirectResponse {
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToRefundQuery::class, $scope->brandIds())->findOrFail($order);

        $announcementFailed = false;

        // Read before the Action moves anything: only a cancelled order takes
        // `RefundOrder`'s unapplied path (ADR-0057 point 9, #6), and the
        // toast has to be able to tell that apart from a real order refund —
        // the order was not refunded, money that was never applied to it was.
        $unapplied = $model->status->isCalledOff();

        try {
            $dispatcher->dispatch(
                RefundOrder::class,
                order: $model,
                reasonCode: $data->reasonCode->value,
                reasonNote: $data->reasonNote,
                // The only thing this controller still contributes to the
                // audit entry (#250): who pressed the button. The Action
                // writes the row, so the sweep and the console commands that
                // also refund leave one too.
                actorUserId: (string) $request->user()->getAuthIdentifier(),
                // The operator's line-and-quantity pick (D-0.8.2-1), or
                // null for the whole order. No amount travels with it: the
                // Action resolves the selection to the gross it sends back,
                // so what the browser showed and what the Gutschrift says
                // are one computation (#7).
                creditLines: $data->creditLines(),
                // #190: product lines the operator ticked as "not handed out
                // yet"; nothing goes back to stock unless named here.
                stockReleases: $data->stockReleaseLines(),
            );
        } catch (ProviderRefusedRefundException $e) {
            throw ValidationException::withMessages([
                'order' => $e->isConfigurationProblem
                    ? __(
                        'This brand\'s :provider account is not usable: :message Nothing was refunded — check the settlement account\'s credentials before trying again.',
                        ['provider' => $e->provider, 'message' => $e->getMessage()],
                    )
                    : __(
                        'The payment provider refused the refund: :message Nothing was recorded here — check the payment in the provider dashboard and reconcile the order by hand if the money did go back.',
                        ['message' => $e->getMessage()],
                    ),
            ]);
        } catch (RefundEventRelayFailedException $e) {
            // Caught before the arm below because it is a `RuntimeException`
            // too, and means the opposite of one: the refund is recorded and
            // the money is back with the payer, only the fan-out inside
            // Konventix failed. `RefundOrder` has already written the audit
            // row with `announcement_failed: true` before rethrowing (#250),
            // so all that is left here is the trace of the request that saw
            // it and the toast that says so.
            report($e);

            $announcementFailed = true;
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        Inertia::flash('toast', match (true) {
            // Deliberately says nothing of the underlying error: the operator
            // can act on "it is recorded, the release did not run", not on a
            // consumer's exception message.
            $announcementFailed => ['type' => 'warning', 'message' => __('The refund is recorded and the money is on its way back, but announcing it inside Konventix failed. The release of the seat is being retried — check the failed jobs before assuming it happened.')],
            // The order was already cancelled and stays cancelled; saying
            // "Order refunded." here would describe something that did not
            // happen (#6).
            $unapplied => ['type' => 'success', 'message' => __('Unapplied payment refunded.')],
            // A line selection that did not come to the whole order leaves
            // it `paid` (D-0.8.2-1): the sale stands for what the buyer
            // kept, and "Order refunded." would describe something that did
            // not happen — the same distinction the unapplied arm makes.
            $data->creditLines() !== null && $model->refresh()->status === OrderStatus::Paid => [
                'type' => 'success',
                'message' => __('Selected lines refunded; the rest of the order stands.'),
            ],
            default => ['type' => 'success', 'message' => __('Order refunded.')],
        });

        return back();
    }
}
