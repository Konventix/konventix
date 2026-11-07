<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Teases an event: Draft → Announced (SPEC.md "Event lifecycle"). The only
 * path to `Announced` — controllers never write `state` directly.
 */
final class AnnounceEvent implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
            if ($event->state !== EventLifecycleState::Draft) {
                throw IllegalEventStateTransitionException::forTransition($event, EventLifecycleState::Announced);
            }

            $event->forceFill(['state' => EventLifecycleState::Announced])->save();

            event(new EventAnnounced(
                eventId: $event->id,
                brandId: $event->brand_id,
                announcedAt: now()->toIso8601String(),
            ));

            EventStateChangeRecorded::dispatch('event.announced', $event->id, $event->brand_id);

            return $event->refresh();
        });
    }
}
