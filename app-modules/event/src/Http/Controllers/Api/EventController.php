<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Event\Actions\AssignVenue;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\UnassignVenue;
use Konventix\Event\Actions\UpdateEventDetails;
use Konventix\Event\Data\EventApiData;
use Konventix\Event\Data\EventData;
use Konventix\Event\Http\Controllers\Api\Concerns\ResolvesApiEvents;
use Konventix\Event\Http\Controllers\Concerns\ReadsEventForm;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\EventsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Http\Api\RouteKey;

/**
 * A brand's events through the token API (#750): the console's form
 * (`Admin\EventAdminController`) over the same Actions. An event is a ULID or
 * `slug:<x>` in the path. `startsAt` and `endsAt` of a write are the wall clock
 * in the event's `timezone`, `2026-11-20 18:00` or with seconds, exactly what
 * the console form takes (the answer gives the instants with their offset). Every
 * write is audited with the token that made it.
 */
final class EventController
{
    use ReadsEventForm, ResolvesApiEvents;

    #[Endpoint(summary: 'List the brand\'s events')]
    #[Returns(list: true, data: EventApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(EventsQuery::class)->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Event $event): array => EventApiData::ofModel($event)->toArray());
    }

    #[Endpoint(summary: 'Show one event')]
    #[Returns(data: EventApiData::class)]
    public function show(string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json(['data' => EventApiData::ofModel($this->event($dispatcher, $event))->toArray()]);
    }

    #[Endpoint(summary: 'Create an event as a draft', errors: ['validation_failed'], request: EventData::class)]
    #[Returns(data: EventApiData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $data = EventData::validateAndCreate($this->wallClockPayload($request));
        $days = $request->has('days') ? $this->validatedDays($request) : [];

        /** @var Event $event */
        $event = $dispatcher->dispatch(CreateEvent::class, $this->brandId($request), $data, $days);

        return response()->json(['data' => EventApiData::ofModel($event->load('venues'))->toArray()], 201);
    }

    /** The whole form is sent again, as in the console; `days` is left alone when the key is absent. */
    #[Endpoint(summary: 'Change an event\'s details', errors: ['validation_failed'], request: EventData::class)]
    #[Returns(data: EventApiData::class)]
    public function update(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->event($dispatcher, $event);
        $data = EventData::validateAndCreate($this->wallClockPayload($request));
        $days = $request->has('days') ? $this->validatedDays($request) : null;

        /** @var Event $updated */
        $updated = $dispatcher->dispatch(UpdateEventDetails::class, $model, $data, $days);

        return response()->json(['data' => EventApiData::ofModel($updated->load('venues'))->toArray()]);
    }

    #[Endpoint(summary: 'Assign a venue to an event', errors: ['validation_failed'], requestShape: ['isPrimary' => 'bool'])]
    #[Returns(data: EventApiData::class)]
    public function assignVenue(Request $request, string $event, string $venue, ActionDispatcher $dispatcher): JsonResponse
    {
        $isPrimary = (bool) $request->validate(['isPrimary' => ['required', 'boolean']])['isPrimary'];

        $model = $dispatcher->dispatch(
            AssignVenue::class, RouteKey::resolve(Event::class, $event), RouteKey::resolve(Venue::class, $venue), $isPrimary,
        );

        return response()->json(['data' => EventApiData::ofModel($model->load('venues'))->toArray()]);
    }

    #[Endpoint(summary: 'Take a venue off an event; the event keeps no primary venue until another is promoted')]
    #[Returns(data: EventApiData::class)]
    public function unassignVenue(string $event, string $venue, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $dispatcher->dispatch(
            UnassignVenue::class, RouteKey::resolve(Event::class, $event), RouteKey::resolve(Venue::class, $venue),
        );

        return response()->json(['data' => EventApiData::ofModel($model->load('venues'))->toArray()]);
    }
}
