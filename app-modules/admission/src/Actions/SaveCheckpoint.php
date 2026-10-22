<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Creates or renames a door checkpoint from the console (entrance PWA design
 * §4.3). Only doors: the console checkpoint (`kind = console`) is the
 * operator console's own and never listed or renamed. Names are unique among
 * the event's doors, compared case-insensitively, because door staff pick a
 * checkpoint by name.
 *
 * The event is Admission's summary row, so the brand is the event's own
 * (ADR-0010) and the dispatcher sees it (addendum §3.2).
 *
 * `$handsOverPickups` makes the door a pickup point (ADR-0087 point 6): its
 * devices may hand over pre-ordered goods. Null keeps what the door has (a
 * new door is not one), so a caller that only renames never switches it off.
 */
final class SaveCheckpoint implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(EventSummary $event, ?Checkpoint $checkpoint, string $name, ?bool $handsOverPickups = null): Checkpoint
    {
        $brandId = $event->brand_id;
        $eventId = $event->event_id;
        $name = trim($name);

        return DB::transaction(function () use ($brandId, $eventId, $checkpoint, $name, $handsOverPickups): Checkpoint {
            if ($checkpoint !== null && ! $this->isDoorOf($checkpoint, $brandId, $eventId)) {
                throw ValidationException::withMessages([
                    'checkpoint' => __('Only a door checkpoint of this event can be renamed.'),
                ]);
            }

            $taken = Checkpoint::withoutBrandScope()
                ->doors()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->when($checkpoint !== null, fn ($query) => $query->whereKeyNot($checkpoint?->id))
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages([
                    'name' => __('This event already has a checkpoint with that name.'),
                ]);
            }

            if ($checkpoint === null) {
                $checkpoint = new Checkpoint([
                    'event_id' => $eventId,
                    'name' => $name,
                    'kind' => CheckpointKind::Door,
                    'hands_over_pickups' => $handsOverPickups ?? false,
                ]);
                $checkpoint->forceFill(['brand_id' => $brandId])->save();

                return $checkpoint;
            }

            $checkpoint->forceFill([
                'name' => $name,
                'hands_over_pickups' => $handsOverPickups ?? $checkpoint->hands_over_pickups,
            ])->save();

            return $checkpoint;
        });
    }

    private function isDoorOf(Checkpoint $checkpoint, string $brandId, string $eventId): bool
    {
        return $checkpoint->brand_id === $brandId
            && $checkpoint->event_id === $eventId
            && $checkpoint->kind === CheckpointKind::Door;
    }
}
