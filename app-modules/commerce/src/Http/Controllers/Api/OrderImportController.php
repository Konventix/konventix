<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Commerce\Actions\Imports\ImportOrder;
use Konventix\Commerce\Data\Imports\ImportOrderData;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Queries\ImportedOrderPaymentsQuery;
use Konventix\Commerce\Queries\ImportedOrdersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Imports\BatchRunner;
use Throwable;

final class OrderImportController
{
    #[Endpoint(summary: 'Import external purchases as paid orders', errors: ['validation_failed', 'http_422'], request: ImportOrderData::class, items: true, query: ['source' => 'string!'])]
    #[Returns(batch: true)]
    public function store(Request $request, BatchRunner $batches, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $source = $this->source($request);

        return $batches->respond($batches->run(
            (array) $request->input('items', []),
            fn (array $item, int $index) => $dispatcher->dispatch(
                ImportOrder::class, $brand, $source, ImportOrderData::validateAndCreate($item), $index,
            ),
            // An unparseable time is the item's own validation failure, not a crash.
            function (array $item): ?CarbonImmutable {
                try {
                    $at = isset($item['at']) && is_string($item['at']) ? $item['at'] : '';
                    $parsed = preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $at) === 1 ? CarbonImmutable::parse($at) : null;

                    // A zone-less or future time runs on the real clock and fails validation there.
                    return $parsed !== null && $parsed->lessThanOrEqualTo(now()->addMinutes(5)) ? $parsed : null;
                } catch (Throwable) {
                    return null;
                }
            },
        ));
    }

    #[Endpoint(summary: 'List the orders imported from a source', errors: ['http_422'], query: ['source' => 'string!'])]
    #[Returns(list: true, shape: ['reference' => '?string', 'id' => 'string', 'payerUserId' => '?string', 'status' => 'string', 'totalGross' => 'string', 'provider' => '?string', 'payments' => [['provider' => 'string', 'status' => 'string', 'amount' => 'string', 'transactionId' => '?string']]])]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $page = $dispatcher->query(ImportedOrdersQuery::class, $this->source($request), (string) $brand->getKey())
            ->cursorPaginate(max(1, min((int) $request->query('limit', 200), 200)));

        $payments = $dispatcher->query(ImportedOrderPaymentsQuery::class)->whereIn('order_id', collect($page->items())->pluck('id'))
            ->orderBy('id')->get()->groupBy('order_id');

        return ListEnvelope::from($page, fn (Order $order): array => [
            'reference' => $order->getAttribute('reference'),
            'id' => $order->id,
            'payerUserId' => $order->payer_user_id,
            'status' => $order->status->value,
            'totalGross' => (string) $order->total_gross,
            'provider' => $payments->get($order->id)?->first()?->provider,
            'payments' => ($payments->get($order->id) ?? collect())->map(fn (Payment $p): array => [
                'provider' => $p->provider,
                'status' => $p->status->value,
                'amount' => (string) $p->amount,
                'transactionId' => $p->provider_transaction_id,
            ])->values()->all(),
        ]);
    }

    private function source(Request $request): string
    {
        $source = (string) $request->query('source', '');
        abort_if($source === '', 422, 'source is required');

        return $source;
    }
}
