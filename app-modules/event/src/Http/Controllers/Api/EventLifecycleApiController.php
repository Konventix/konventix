<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Actions\AnnounceEvent;
use Konventix\Event\Actions\ArchiveEvent;
use Konventix\Event\Actions\CancelEvent;
use Konventix\Event\Actions\ConcludeEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Actions\UndoStartEvent;
use Konventix\Event\Actions\UnpublishEvent;
use Konventix\Event\Data\EventCancelApiData;
use Konventix\Event\Data\EventConfirmApiData;
use Konventix\Event\Data\EventTransitionApiData;
use Konventix\Event\Data\EventWarningData;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Http\Controllers\Api\Concerns\ResolvesApiEvents;
use Konventix\Event\Models\Event;
use Konventix\Event\Support\ConfirmedEventName;
use Konventix\Event\Support\EarlyStartWarning;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * An event's lifecycle through the token API (#750, D-V1-18): the console's
 * eight buttons (`Admin\EventLifecycleController`) over the same Actions, which
 * own every guard and write the audit entry naming the token (D-EVL-05). An
 * illegal move, or a Conclude before the event's end, is a 422 on `state`.
 *
 * The one-way changes (Conclude, Cancel, Archive; D-EVL-02) are API only and
 * need the event's name in the body, compared as the console's dialog does
 * (`ConfirmedEventName`); a missing or wrong name is a 422 on `name` and
 * nothing happens. A caller without the capability gets its 403 before the
 * name is looked at. Start does not block an early start, it answers a
 * warning (D-EVL-03). No call here sends a mail: the listeners of the other
 * modules only project state, close rooms and start retention clocks.
 */
final class EventLifecycleApiController
{
    use ResolvesApiEvents;

    #[Endpoint(summary: 'Announce a draft event: its event page opens, nothing is mailed', errors: ['validation_failed'])]
    #[Returns(data: EventTransitionApiData::class)]
    public function announce(string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->transition($dispatcher, $event, AnnounceEvent::class);
    }

    #[Endpoint(summary: 'Publish an event: programme and tournament pages open, nothing is mailed', errors: ['validation_failed'])]
    #[Returns(data: EventTransitionApiData::class)]
    public function publish(string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->transition($dispatcher, $event, PublishEvent::class);
    }

    #[Endpoint(summary: 'Take a published event back to announced', errors: ['validation_failed'])]
    #[Returns(data: EventTransitionApiData::class)]
    public function unpublish(string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->transition($dispatcher, $event, UnpublishEvent::class);
    }

    #[Endpoint(summary: 'Start a published event; warns, and goes through, when it begins more than a day away', errors: ['validation_failed'])]
    #[Returns(data: EventTransitionApiData::class)]
    public function start(string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->event($dispatcher, $event);
        $warning = EarlyStartWarning::for($model);

        return $this->transition($dispatcher, $event, StartEvent::class, warnings: $warning === null ? [] : [$warning], model: $model);
    }

    #[Endpoint(summary: 'Take a start back: a running event goes back to published, check-ins stay', errors: ['validation_failed'])]
    #[Returns(data: EventTransitionApiData::class)]
    public function undoStart(string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->transition($dispatcher, $event, UndoStartEvent::class);
    }

    #[Endpoint(summary: 'Conclude an event, for good: hub access ends, rooms close, retention clocks start', errors: ['validation_failed'], request: EventConfirmApiData::class)]
    #[Returns(data: EventTransitionApiData::class)]
    public function conclude(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->event($dispatcher, $event);
        $body = EventConfirmApiData::validateAndCreate($request->all());
        $this->confirmName($dispatcher, ConcludeEvent::class, $model, $body->name);

        return $this->transition($dispatcher, $event, ConcludeEvent::class, model: $model);
    }

    #[Endpoint(summary: 'Call an event off, for good; nothing is refunded or mailed', errors: ['validation_failed'], request: EventCancelApiData::class)]
    #[Returns(data: EventTransitionApiData::class)]
    public function cancel(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->event($dispatcher, $event);
        $body = EventCancelApiData::validateAndCreate($request->all());
        $this->confirmName($dispatcher, CancelEvent::class, $model, $body->name);

        return $this->transition($dispatcher, $event, CancelEvent::class, [$body->reasonCode], model: $model);
    }

    #[Endpoint(summary: 'Archive a concluded or cancelled event, for good', errors: ['validation_failed'], request: EventConfirmApiData::class)]
    #[Returns(data: EventTransitionApiData::class)]
    public function archive(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->event($dispatcher, $event);
        $body = EventConfirmApiData::validateAndCreate($request->all());
        $this->confirmName($dispatcher, ArchiveEvent::class, $model, $body->name);

        return $this->transition($dispatcher, $event, ArchiveEvent::class, model: $model);
    }

    /**
     * The name is compared only for a caller who may run the Action: the
     * dispatch below then answers the 403, not a hint about the name.
     *
     * @param  class-string  $action
     */
    private function confirmName(ActionDispatcher $dispatcher, string $action, Event $event, string $typed): void
    {
        if ($dispatcher->can($action, $event)) {
            ConfirmedEventName::require($typed, $event);
        }
    }

    /**
     * @param  class-string  $action
     * @param  list<string>  $arguments
     * @param  list<EventWarningData>  $warnings
     */
    private function transition(ActionDispatcher $dispatcher, string $key, string $action, array $arguments = [], array $warnings = [], ?Event $model = null): JsonResponse
    {
        $model ??= $this->event($dispatcher, $key);

        try {
            /** @var Event $changed */
            $changed = $dispatcher->dispatch($action, $model, ...$arguments);
        } catch (IllegalEventStateTransitionException $e) {
            // A move the lifecycle does not allow, nothing changed: the console shows the same refusal.
            throw ValidationException::withMessages(['state' => $e->getMessage()]);
        }

        return response()->json(['data' => EventTransitionApiData::of($changed->load('venues'), $warnings)->toArray()]);
    }
}
