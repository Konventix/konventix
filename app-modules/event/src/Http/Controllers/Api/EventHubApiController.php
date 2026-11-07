<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Event\Actions\SaveEventHubLayout;
use Konventix\Event\Data\EventHubLayoutApiData;
use Konventix\Event\Data\UpdateHubLayoutData;
use Konventix\Event\Http\Controllers\Api\Concerns\ResolvesApiEvents;
use Konventix\Event\Models\Event;
use Konventix\Event\Queries\EditableEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * An event's live hub layout through the token API (#750): the console's hub
 * page (`Admin\EventHubLayoutController`) over the same Query and Action. The
 * whole layout is sent every time, an empty `cards` list hides everything; keys
 * the registry does not know are kept as stored and ignored at render time.
 */
final class EventHubApiController
{
    use ResolvesApiEvents;

    #[Endpoint(summary: 'The live hub layout of an event: card keys in display order, each shown or hidden')]
    #[Returns(data: EventHubLayoutApiData::class)]
    public function show(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json(['data' => EventHubLayoutApiData::ofLayout($this->editable($request, $event, $dispatcher)->hubLayout)->toArray()]);
    }

    #[Endpoint(summary: 'Replace the live hub layout of an event', errors: ['validation_failed'], request: UpdateHubLayoutData::class)]
    #[Returns(data: EventHubLayoutApiData::class)]
    public function update(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->editable($request, $event, $dispatcher);

        $layout = $dispatcher->dispatch(SaveEventHubLayout::class, $model, UpdateHubLayoutData::validateAndCreate($request->all()));

        return response()->json(['data' => EventHubLayoutApiData::ofLayout($layout)->toArray()]);
    }

    private function editable(Request $request, string $event, ActionDispatcher $dispatcher): Event
    {
        return $this->byKey($dispatcher->query(EditableEventQuery::class, [$this->brandId($request)], ['hubLayout']), $event);
    }
}
