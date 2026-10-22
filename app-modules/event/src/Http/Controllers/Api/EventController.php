<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Event\Actions\AssignVenue;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\EventsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Http\Api\RouteKey;

final class EventController
{
    #[Endpoint(summary: 'List the brand\'s events')]
    #[Returns(list: true, shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'description' => '?string', 'startsAt' => 'datetime', 'endsAt' => 'datetime', 'timezone' => 'string', 'state' => 'string', 'visibility' => 'string', 'publishedAt' => '?datetime', 'concludedAt' => '?datetime', 'primaryVenue' => '?string'])]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(EventsQuery::class)->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Event $event): array => self::map($event));
    }

    #[Endpoint(summary: 'Show one event')]
    #[Returns(shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'description' => '?string', 'startsAt' => 'datetime', 'endsAt' => 'datetime', 'timezone' => 'string', 'state' => 'string', 'visibility' => 'string', 'publishedAt' => '?datetime', 'concludedAt' => '?datetime', 'primaryVenue' => '?string'])]
    public function show(string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($dispatcher, $event);

        return response()->json(['data' => self::map($model)]);
    }

    #[Endpoint(summary: 'Assign a venue to an event', errors: ['validation_failed'], requestShape: ['isPrimary' => 'bool'])]
    #[Returns(shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'description' => '?string', 'startsAt' => 'datetime', 'endsAt' => 'datetime', 'timezone' => 'string', 'state' => 'string', 'visibility' => 'string', 'publishedAt' => '?datetime', 'concludedAt' => '?datetime', 'primaryVenue' => '?string'])]
    public function assignVenue(Request $request, string $event, string $venue, ActionDispatcher $dispatcher): JsonResponse
    {
        $isPrimary = (bool) $request->validate(['isPrimary' => ['required', 'boolean']])['isPrimary'];

        $model = $dispatcher->dispatch(
            AssignVenue::class, RouteKey::resolve(Event::class, $event), RouteKey::resolve(Venue::class, $venue), $isPrimary,
        );

        return response()->json(['data' => self::map($model->load('venues'))]);
    }

    private function find(ActionDispatcher $dispatcher, string $key): Event
    {
        $found = RouteKey::resolve(Event::class, $key);

        // The read capability, checked on the same builder the list uses.
        return $dispatcher->query(EventsQuery::class)->whereKey($found->getKey())->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(Event $event): array
    {
        return [
            'id' => $event->id,
            'slug' => $event->slug,
            'name' => $event->name,
            'description' => $event->description,
            // ISO 8601 with the event zone's offset, beside `timezone`
            // (ADR-0027, ADR-0088): the same instant the wall clock is.
            'startsAt' => $event->startsAtInstant()->toIso8601String(),
            'endsAt' => $event->endsAtInstant()->toIso8601String(),
            'timezone' => $event->timezone,
            'state' => $event->state->value,
            'visibility' => $event->visibility->value,
            'publishedAt' => $event->published_at?->toIso8601ZuluString(),
            'concludedAt' => $event->concluded_at?->toIso8601ZuluString(),
            'primaryVenue' => $event->primaryVenue()?->slug,
        ];
    }
}
