<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Event\Actions\Imports\ImportEvent;
use Konventix\Event\Data\Imports\ImportEventData;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Imports\BatchRunner;
use Throwable;

final class EventImportController
{
    #[Endpoint(summary: 'Import events, one result per item', errors: ['validation_failed', 'http_422'], request: ImportEventData::class, items: true, query: ['source' => 'string!'])]
    #[Returns(batch: true)]
    public function __invoke(Request $request, BatchRunner $batches, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $source = (string) $request->query('source', '');
        abort_if($source === '', 422, 'source is required');

        return $batches->respond($batches->run(
            (array) $request->input('items', []),
            fn (array $item, int $index) => $dispatcher->dispatch(
                ImportEvent::class, $brand, $source, ImportEventData::validateAndCreate($item), $index,
            ),
            // An unparseable time is the item's own validation failure, not a crash.
            function (array $item): ?CarbonImmutable {
                try {
                    $at = $item['publishedAt'] ?? $item['startsAt'] ?? null;

                    return $at === null ? null : ImportEvent::clockFor((string) $at, (string) ($item['timezone'] ?? 'UTC'));
                } catch (Throwable) {
                    return null;
                }
            },
        ));
    }
}
