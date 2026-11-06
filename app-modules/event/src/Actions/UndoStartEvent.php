<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Takes back a start: Running → Published (SPEC.md "Event lifecycle", #672).
 * `StartEvent` is an explicit operator decision, and so is its reversal; the
 * Start button sits next to others and was pressed by mistake once, 15 days
 * before the event.
 *
 * Legal from `Running` only. Whatever happened while it ran stays: check-ins
 * are Admission's rows and nothing here touches them. Concluding, cancelling
 * and archiving remain one-way. The event is announced as `EventStartUndone`,
 * not as a second `EventPublished`, whose listeners are not written to hear
 * it twice (see the event's docblock).
 *
 * Same capability and row rule as `StartEvent`: whoever may start may undo.
 */
final class UndoStartEvent implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
        $actor = app(ActorContext::class)->current();

        return DB::transaction(function () use ($event, $actor): Event {
            if ($event->state !== EventLifecycleState::Running) {
                throw IllegalEventStateTransitionException::forTransition($event, EventLifecycleState::Published);
            }

            // The model write also bumps the console shell's cached running
            // list (`BumpsConsoleShellOnWrite`), exactly as `StartEvent`'s does.
            $event->forceFill(['state' => EventLifecycleState::Published])->save();

            event(new EventStartUndone(
                eventId: $event->id,
                brandId: $event->brand_id,
                undoneAt: now()->toIso8601String(),
                actorUserId: $actor?->type === ActorType::User ? $actor->id : null,
            ));

            return $event->refresh();
        });
    }
}
