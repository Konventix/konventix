<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\CancelUncollectedOnSiteOrders;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Models\IssuedAdmission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\AdmissionForRegistrationQuery;
use Konventix\Commerce\Queries\OrderRegistrationsQuery;
use Konventix\Commerce\Queries\OrdersToBookQuery;
use Konventix\Commerce\Queries\PosOrdersQuery;
use Konventix\Commerce\Queries\UncollectedOnSiteOrdersQuery;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use RuntimeException;

/**
 * Operator console, "Kasse" (#360, ADR-0018): the door cash desk. A person
 * who holds `BookPayment` takes the money of an order that waits for it
 * (cash, or the SumUp card terminal, ADR-0072) and sees the ticket appear.
 * Its own capability, deliberately not the check-in one: a pure scan account
 * neither sees nor reaches this page. Every route spends the `commerce-pos`
 * budget.
 *
 * Event-addressed: the URL names the event, the list narrows to the orders
 * Commerce linked to it (`orders.event_id`, #359) inside the console's
 * brands, so an event of another brand lists nothing. Commerce holds no
 * event or seat data (ADR-0004), so neither is shown.
 *
 * Dispatcher-only (ADR-0015): reads through Queries, writes through
 * `BookPayment` and `CancelUncollectedOnSiteOrders`. Each write finds its
 * order through the Query that carries the write's own capability, so the 403
 * comes before any 404.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class PosController
{
    private const int LIST_LIMIT = 50;

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users): Response
    {
        $brandIds = $scope->brandIds();
        $search = trim($request->string('search')->toString());

        $orders = $dispatcher->query(PosOrdersQuery::class, $brandIds, $event, $search)
            ->orderBy('orders.created_at')
            ->orderBy('orders.id')
            ->limit(self::LIST_LIMIT + 1)
            ->get();

        $truncated = $orders->count() > self::LIST_LIMIT;
        $orders = $orders->take(self::LIST_LIMIT);

        $names = $users->namesFor(
            array_values(array_unique(array_filter($orders->map(fn (Order $order): ?string => $order->payer_user_id)->all()))),
            $brandIds,
        );

        return Inertia::render('admin/pos/Index', [
            'event' => ['id' => $event],
            'orders' => $orders->map(fn (Order $order): array => [
                'id' => $order->getKey(),
                'reference' => SettlementInstructions::orderReference($order),
                'buyerName' => $names[$order->payer_user_id]['name'] ?? $order->billing_party?->displayName(),
                'email' => $names[$order->payer_user_id]['email'] ?? $order->billing_party?->email,
                'currency' => $order->currency,
                'totalGross' => $order->total_gross,
                'reversed' => $order->status === OrderStatus::PaymentReversed,
            ])->values()->all(),
            'truncated' => $truncated,
            'filters' => ['search' => $search === '' ? null : $search],
            'canCancelUncollected' => $dispatcher->can(CancelUncollectedOnSiteOrders::class, $event, $brandIds),
        ]);
    }

    /**
     * "Bar" or "Karte (SumUp)": books the order's whole gross as received now
     * (the brand's today, so the payment is stamped with the current instant).
     * A card booking may name the terminal's transaction number as its
     * reference. The Action's refusals become a form error, not a 500.
     */
    public function book(Request $request, string $event, string $order, ActionDispatcher $dispatcher, ConsoleScope $scope, PaymentWindow $window): RedirectResponse
    {
        $brandIds = $scope->brandIds();

        // `BookPayment`'s own Query (403 before 404), narrowed to the event: an
        // order that was paid or cancelled meanwhile is still found, so the
        // Action refuses it under the order lock with a message the cashier
        // can read, instead of a 404 error page.
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToBookQuery::class, $brandIds)
            ->where('event_id', $event)
            ->findOrFail($order);

        $data = $request->validate([
            'method' => ['required', Rule::in([PaymentMethod::Cash->value, PaymentMethod::CardTerminal->value])],
            'reference' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{4,12}$/'],
        ]);

        $method = PaymentMethod::from($data['method']);
        $reference = $method === PaymentMethod::CardTerminal && ($data['reference'] ?? '') !== ''
            ? $data['reference']
            : null;

        $receivedAt = $window->receivedAtOn($model->brand_id, $window->brandToday($model->brand_id)) ?? Date::now();

        try {
            $dispatcher->dispatch(BookPayment::class, $model, $method, $model->total_gross, $receivedAt, $reference, null, false);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        return back();
    }

    /**
     * The poll after a booking: whether the order is settled and which tickets
     * Admission has issued for its registrations (Commerce's read model of
     * the issue events). Absent tickets are normal for a few seconds; the page
     * asks again.
     */
    public function status(string $event, string $order, ActionDispatcher $dispatcher, ConsoleScope $scope): JsonResponse
    {
        $brandIds = $scope->brandIds();

        // `BookPayment`'s own Query: the 403 comes first, then 404 for an order of another event or brand.
        /** @var Order $model */
        $model = $dispatcher->query(OrdersToBookQuery::class, $brandIds)
            ->where('event_id', $event)
            ->findOrFail($order);

        $registrationIds = $dispatcher->query(OrderRegistrationsQuery::class, $brandIds, $model->getKey())
            ->pluck('settles_ref')
            ->unique()
            ->values();

        // Every admission of every registration (a registration of several
        // places has several tickets); a registration counts as served once
        // it has at least one.
        $perRegistration = $registrationIds->map(fn (string $registrationId): Collection => $dispatcher
            ->query(AdmissionForRegistrationQuery::class, $brandIds, $registrationId)
            ->get());

        $served = $perRegistration->filter(fn (Collection $admissions): bool => $admissions->isNotEmpty())->count();

        $tickets = $perRegistration
            ->flatten(1)
            ->map(fn (IssuedAdmission $admission): array => [
                'reference' => $admission->ticket_reference,
                'issuedAt' => $admission->issued_at->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'paid' => $model->status === OrderStatus::Paid,
            'expected' => $registrationIds->count(),
            'tickets' => $tickets->all(),
            'ready' => $model->status === OrderStatus::Paid && $served >= $registrationIds->count() && $tickets->isNotEmpty(),
        ]);
    }

    /**
     * The orders "cancel all uncollected on-site orders" would cancel — the
     * same selection the Action works through.
     */
    public function uncollected(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users): JsonResponse
    {
        $brandIds = $scope->brandIds();
        $orders = $dispatcher->query(UncollectedOnSiteOrdersQuery::class, $brandIds, $event)
            ->orderBy('created_at')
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
            ])->values()->all(),
        ]);
    }

    public function cancelUncollected(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        // The orders the operator saw on the preview: nothing else is cancelled.
        $validated = $request->validate([
            'orderIds' => ['required', 'array'],
            'orderIds.*' => ['string'],
        ]);

        // The Query first: the 403 comes before anything is written.
        $dispatcher->query(UncollectedOnSiteOrdersQuery::class, $scope->brandIds(), $event);

        $outcome = $dispatcher->dispatch(CancelUncollectedOnSiteOrders::class, $event, $scope->brandIds(), array_values($validated['orderIds']));

        Inertia::flash('bulkCancel', $outcome->toArray());

        return back();
    }
}
