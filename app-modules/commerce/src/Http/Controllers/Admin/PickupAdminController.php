<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\ExportPickingList;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Actions\MarkLinePrepared;
use Konventix\Commerce\Data\HandOverRequestData;
use Konventix\Commerce\Data\PrepareLinesRequestData;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\PickupListFilter;
use Konventix\Commerce\Exceptions\HandoverRefusedException;
use Konventix\Commerce\Fulfillment\PickingListReader;
use Konventix\Commerce\Fulfillment\PickupConsole;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Queries\PickupLinesQuery;
use Konventix\Commerce\Queries\PickupOrdersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Exports\ExcelCsv;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console, "Abholungen" (F5d, D-COM-23, D-COM-24, D-COM-31,
 * D-COM-33): the pickup point of one event. The people at the infopoint see
 * the paid orders with goods to collect, find one by code, name or reference,
 * pack its lines ("prepared") and hand them over — by the unit, the rest
 * stays — with the age confirmation the 16/18 goods ask for; the picking list
 * adds the goods up per variant for the buying and the packing.
 *
 * Event-addressed: the URL names the event, every list and finder narrows to
 * the orders Commerce linked to it (`orders.event_id`) inside the console's
 * brands, so an event or order of another brand reads as nothing. The page is
 * for a desktop or tablet at the counter (big touch targets); the entrance
 * app's scan mode is the other way in and may follow (ADR-0087 point 6).
 *
 * Dispatcher-only (ADR-0015): reads through `PickupOrdersQuery` and
 * `PickupLinesQuery`, writes through `MarkLinePrepared` and `HandOverLines` —
 * the F5b Actions, no write path of its own — and the picking list's export
 * records itself through `ExportPickingList`. The capability is
 * `commerce.manage-products` everywhere (D-COM-31); every Query is asked
 * before anything else about the request is looked at, so the 403 comes
 * before any 404. An Action's refusal becomes a form error, not a 500.
 * Whoever shows the code collects: nothing here asks who the collector is.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class PickupAdminController
{
    private const int SEARCH_LIMIT = 100;

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, PickupConsole $console): Response
    {
        $brandIds = $scope->brandIds();
        $search = $this->search($request);
        $order = $request->query('order');
        $status = $request->query('status');

        $orders = $dispatcher->query(PickupOrdersQuery::class, $brandIds, $event, $search ?? '');

        $page = $console->page(
            orders: $orders,
            brandIds: $brandIds,
            eventId: $event,
            filter: PickupListFilter::fromRequest(is_string($status) ? $status : null),
            search: $search,
            limit: $request->integer('limit', PickupConsole::PAGE),
            selectedOrderId: is_string($order) && $order !== '' ? $order : null,
        );

        return Inertia::render('admin/pickups/Index', $page->toArray());
    }

    /**
     * "Prepared": the packer marks the ticked lines, or — none ticked — every
     * line of the order that is not packed yet. Each line is its own
     * `MarkLinePrepared` call (a second prepare of one is a no-op, so a double
     * tap at the packing table is harmless).
     */
    public function prepare(string $event, string $order, PrepareLinesRequestData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findOrder($dispatcher, $scope, $event, $order);

        $lines = $dispatcher->query(PickupLinesQuery::class, $scope->brandIds(), (string) $model->getKey())
            ->when(
                $data->orderLineIds === null,
                fn ($lines) => $lines->where('order_lines.fulfillment_status', FulfillmentStatus::Paid->value),
                fn ($lines) => $lines->whereKey($data->orderLineIds),
            )
            ->orderBy('order_lines.position')
            ->get();

        if ($lines->isEmpty() || ($data->orderLineIds !== null && $lines->count() !== count(array_unique($data->orderLineIds)))) {
            throw ValidationException::withMessages(['handover' => $data->orderLineIds === null
                ? __('Every line of this order is prepared already.')
                : HandoverRefusedException::notOfOrder()->getMessage()]);
        }

        try {
            foreach ($lines as $line) {
                /** @var OrderLine $line */
                $dispatcher->dispatch(MarkLinePrepared::class, $line);
            }
        } catch (HandoverRefusedException $e) {
            throw ValidationException::withMessages(['handover' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Marked as prepared.')]);

        return back();
    }

    /**
     * The handover: a quantity per line and, where a line is marked 16 or 18,
     * the confirmation that the person collecting is old enough (D-COM-33).
     */
    public function handOver(string $event, string $order, HandOverRequestData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findOrder($dispatcher, $scope, $event, $order);

        try {
            $dispatcher->dispatch(HandOverLines::class, $model, $data->quantities(), $data->ageConfirmed);
        } catch (HandoverRefusedException $e) {
            throw ValidationException::withMessages(['handover' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Handed over.')]);

        return back();
    }

    /** The picking list as a page (the brief's "Kommissionierliste"). */
    public function pickingList(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, PickingListReader $reader): Response
    {
        $brandIds = $scope->brandIds();
        $orders = $dispatcher->query(PickupOrdersQuery::class, $brandIds, $event);

        return Inertia::render('admin/pickups/PickingList', $reader->page($orders, $brandIds, $event)->toArray());
    }

    /**
     * The picking list as a CSV in the console's Excel dialect. The export is
     * recorded before the stream starts (`ExportPickingList`); an event with
     * no pickup order has nothing to record and streams the header alone.
     */
    public function pickingListCsv(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, PickingListReader $reader): StreamedResponse
    {
        $brandIds = $scope->brandIds();
        $orders = $dispatcher->query(PickupOrdersQuery::class, $brandIds, $event);
        $list = $reader->page($orders, $brandIds, $event);

        if ($list->orderCount > 0) {
            /** @var list<string> $exportedBrands */
            $exportedBrands = $orders->clone()->distinct()->orderBy('orders.brand_id')->pluck('orders.brand_id')->map(strval(...))->all();

            $dispatcher->dispatch(ExportPickingList::class, $event, $exportedBrands, [
                'orders' => $list->orderCount,
                'rows' => count($list->rows),
            ]);
        }

        return response()->streamDownload(function () use ($list): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            ExcelCsv::begin($out);
            ExcelCsv::put($out, [
                __('Product'), __('SKU'), __('Total'), __('Prepared'), __('Still to prepare'), __('Handed over'), __('Deposit (gross)'), __('Currency'),
            ]);

            foreach ($list->rows as $row) {
                ExcelCsv::put($out, [
                    ExcelCsv::cell($row->label),
                    ExcelCsv::cell($row->sku),
                    $row->total,
                    $row->prepared,
                    $row->open,
                    $row->handedOver,
                    $row->depositGross === null ? '' : str_replace('.', ',', $row->depositGross),
                    $row->currency,
                ]);
            }

            fclose($out);
        }, 'picking-list-'.$event.'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * The order a write acts on, found through the Query that carries the
     * write's own capability and narrowed to the event: 403 before 404, and an
     * order of another event or brand is simply not there.
     */
    private function findOrder(ActionDispatcher $dispatcher, ConsoleScope $scope, string $event, string $order): Order
    {
        /** @var Order|null $model */
        $model = $dispatcher->query(PickupOrdersQuery::class, $scope->brandIds(), $event)->find($order);

        abort_if($model === null, 404);

        return $model;
    }

    private function search(Request $request): ?string
    {
        $typed = $request->query('search');
        $term = is_string($typed) ? mb_substr(trim($typed), 0, self::SEARCH_LIMIT) : '';

        return $term === '' ? null : $term;
    }
}
