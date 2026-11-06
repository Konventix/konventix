<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Marks that an event has ended (SPEC.md "Event lifecycle"). This is what
 * starts retention clocks in Compliance and closes the event for ticket
 * self-service (ADR-0092).
 *
 * Legal from `Running`, and — D-EVT-17 — from `Published` and `Announced` once
 * the event's end has passed (wall clock in the event's zone, ADR-0027), in
 * one step and without a `StartEvent` in between: an event that is over need
 * not be "started" first. Before the end those two states still refuse.
 * Controllers never write `state` or `concluded_at` directly.
 */
final class ConcludeEvent implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
        EventLifecycleState::Running,
    ];

    /**
     * Legal only once `Event::hasEnded()` (D-EVT-17).
     *
     * @var list<EventLifecycleState>
     */
    private const array LEGAL_FROM_STATES_ONCE_ENDED = [
        EventLifecycleState::Published,
        EventLifecycleState::Announced,
    ];

    public function handle(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            $this->guardTransition($event);

            $event->forceFill([
                'state' => EventLifecycleState::Concluded,
                'concluded_at' => now(),
            ])->save();

            event(new EventConcluded(
                eventId: $event->id,
                brandId: $event->brand_id,
                concludedAt: $event->concluded_at->toIso8601String(),
            ));

            EventStateChangeRecorded::dispatch('event.concluded', $event->id, $event->brand_id);

            return $event->refresh();
        });
    }

    private function guardTransition(Event $event): void
    {
        if (in_array($event->state, self::LEGAL_FROM_STATES, true)) {
            return;
        }

        if (! in_array($event->state, self::LEGAL_FROM_STATES_ONCE_ENDED, true)) {
            throw IllegalEventStateTransitionException::forTransition($event, EventLifecycleState::Concluded);
        }

        if (! $event->hasEnded()) {
            throw IllegalEventStateTransitionException::beforeEnd($event, EventLifecycleState::Concluded);
        }
    }
}
