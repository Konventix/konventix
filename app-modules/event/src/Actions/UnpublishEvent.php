<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Withdraws an event from public view (SPEC.md "Event lifecycle").
 *
 * Legal from `Published` only, returning the event to `Announced` — the
 * event's own progress is not discarded back to `Draft`. Controllers never
 * write `state` or `published_at` directly.
 */
final class UnpublishEvent implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::PublishEvent;
    }

    /** R19: the event's brand must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @var list<EventLifecycleState>
     */
    private const array LEGAL_FROM_STATES = [
        EventLifecycleState::Published,
    ];

    public function handle(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            $this->guardTransition($event);

            $event->forceFill([
                'state' => EventLifecycleState::Announced,
                'published_at' => null,
            ])->save();

            event(new EventUnpublished(
                eventId: $event->id,
                brandId: $event->brand_id,
            ));

            EventStateChangeRecorded::dispatch('event.unpublished', $event->id, $event->brand_id);

            return $event->refresh();
        });
    }

    private function guardTransition(Event $event): void
    {
        if (! in_array($event->state, self::LEGAL_FROM_STATES, true)) {
            throw IllegalEventStateTransitionException::forTransition($event, EventLifecycleState::Announced);
        }
    }
}
