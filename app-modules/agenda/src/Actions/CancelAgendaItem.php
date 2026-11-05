<?php

declare(strict_types=1);

namespace Konventix\Agenda\Actions;

use BackedEnum;
use Konventix\Agenda\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Events\AgendaActionRecorded;
use Konventix\Agenda\Events\AgendaItemCancelled;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Calls a programme entry off (design §4.2, D-AGD-08).
 *
 * The row stays. A cancelled item is still on the public page, struck
 * through and carrying its reason, because somebody who planned an
 * afternoon around it has to be told — a row that simply disappears tells
 * them nothing.
 *
 * One rule, two halves: **always persist, emit only on Published →
 * Cancelled.**
 *
 * Persisting always is what lets an organizer correct the reason — "doch
 * nicht krank, verschoben auf Sonntag" over "Referent krank" — on an item
 * that is already off. An early return there would have written nothing
 * and still looked like a successful save to the caller.
 *
 * Emitting only on the transition out of `Published` is design §7's
 * trigger read literally: "a *published* item is cancelled". A draft
 * nobody could see is not news, and a consumer that mailed "Lötkurs 15:00
 * fällt aus" for it would be announcing an event that never existed —
 * the same reasoning that keeps `SaveAgendaItem` quiet when a draft moves.
 * Re-cancelling something already cancelled says it a second time, which
 * is the bug the guard on `PublishAgendaItem` avoids in the other
 * direction.
 *
 * The event goes out through `AfterCommit`, like `PublishAgendaItem`'s (#662).
 */
final class CancelAgendaItem implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(AgendaItem $item, ?string $reason): AgendaItem
    {
        $wasPublished = $item->state === ItemState::Published;

        $item->fill([
            'state' => ItemState::Cancelled,
            'cancelled_reason' => $reason,
        ])->save();

        if ($wasPublished) {
            AfterCommit::dispatch(new AgendaItemCancelled(
                agendaItemId: $item->id,
                eventId: $item->event_id,
                brandId: $item->brand_id,
                reason: $reason,
            ));
        }

        AgendaActionRecorded::dispatch('agenda.item-cancelled', $item->id, $item->brand_id, ['event_id' => $item->event_id, 'was_published' => $wasPublished]);

        return $item;
    }
}
