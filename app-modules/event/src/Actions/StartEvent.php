<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Opens the doors: Published → Running (SPEC.md "Event lifecycle"). An
 * explicit operator decision, not clock-derived (see EventStarted's
 * docblock) — and the missing link that made `Running` legally reachable
 * through the Action layer at all (TODO.md).
 */
final class StartEvent implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(Event $event): Event
    {
        return DB::transaction(function () use ($event): Event {
            if ($event->state !== EventLifecycleState::Published) {
                throw IllegalEventStateTransitionException::forTransition($event, EventLifecycleState::Running);
            }

            $event->forceFill(['state' => EventLifecycleState::Running])->save();

            event(new EventStarted(
                eventId: $event->id,
                brandId: $event->brand_id,
                startedAt: now()->toIso8601String(),
            ));

            EventStateChangeRecorded::dispatch('event.started', $event->id, $event->brand_id);

            return $event->refresh();
        });
    }
}
