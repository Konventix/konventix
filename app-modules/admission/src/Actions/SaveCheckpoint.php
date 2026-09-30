<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\Checkpoint;

/**
 * Creates or renames a door checkpoint from the console (entrance PWA design
 * §4.3). Only doors: the console checkpoint (`kind = console`) is the
 * operator console's own and never listed or renamed. Names are unique among
 * the event's doors, compared case-insensitively, because door staff pick a
 * checkpoint by name.
 */
final class SaveCheckpoint
{
    /**
     * @throws ValidationException
     */
    public function handle(string $brandId, string $eventId, ?Checkpoint $checkpoint, string $name): Checkpoint
    {
        $name = trim($name);

        return DB::transaction(function () use ($brandId, $eventId, $checkpoint, $name): Checkpoint {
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
                ]);
                $checkpoint->forceFill(['brand_id' => $brandId])->save();

                return $checkpoint;
            }

            $checkpoint->forceFill(['name' => $name])->save();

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
