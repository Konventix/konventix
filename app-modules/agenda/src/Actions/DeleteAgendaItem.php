<?php

declare(strict_types=1);

namespace Konventix\Agenda\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Agenda\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Events\AgendaActionRecorded;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Deleting is for the item that should never have been there. An item
 * somebody has already seen is *cancelled*, not deleted (D-AGD-08).
 *
 * Final review, I2 (option b), moved here from the controller when Agenda
 * was converted to ADR-0015: a *published* item refuses the delete outright.
 * A flagged, published item deleted straight (rather than called off) left a
 * board pause `GuardsPauseWrites` refuses to let anyone remove and
 * `agenda:announce-items` cannot restate away, because the item it pointed at
 * was gone — only database surgery cleared it. The refusal lands on the same
 * `item` error key the page already reads for this form.
 */
final class DeleteAgendaItem implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(AgendaItem $item): void
    {
        if ($item->state === ItemState::Published) {
            throw ValidationException::withMessages([
                'item' => __('Call it off first.'),
            ]);
        }

        $item->delete();

        AgendaActionRecorded::dispatch('agenda.item-deleted', $item->id, $item->brand_id, ['event_id' => $item->event_id, 'title' => $item->title]);
    }
}
