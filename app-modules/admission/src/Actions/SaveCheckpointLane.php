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
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Adds or renames a lane of a door checkpoint (#655, D-BDG-13). Names are
 * unique within the checkpoint, case-insensitively, because the selects on
 * the Devices and Label stations tabs show them by name. A new lane goes to
 * the end of the checkpoint's order.
 */
final class SaveCheckpointLane implements AuthorizesRows, AuthorizingAction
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
    public function handle(Checkpoint $checkpoint, ?CheckpointLane $lane, string $name): CheckpointLane
    {
        $name = trim($name);

        if ($checkpoint->kind !== CheckpointKind::Door || ($lane !== null && $lane->checkpoint_id !== $checkpoint->id)) {
            throw ValidationException::withMessages([
                'checkpoint' => __('Only a door checkpoint can have lanes.'),
            ]);
        }

        return DB::transaction(function () use ($checkpoint, $lane, $name): CheckpointLane {
            // Serialise concurrent edits of one checkpoint's lanes.
            Checkpoint::withoutBrandScope()->whereKey($checkpoint->id)->lockForUpdate()->first();

            $siblings = CheckpointLane::withoutBrandScope()
                ->where('brand_id', $checkpoint->brand_id)
                ->where('checkpoint_id', $checkpoint->id);

            $taken = (clone $siblings)
                ->when($lane !== null, fn ($query) => $query->whereKeyNot($lane?->id))
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages([
                    'name' => __('This checkpoint already has a lane with that name.'),
                ]);
            }

            if ($lane !== null) {
                $lane->forceFill(['name' => $name])->save();

                return $lane;
            }

            $lane = new CheckpointLane([
                'checkpoint_id' => $checkpoint->id,
                'name' => $name,
                'sort_order' => ((int) $siblings->max('sort_order')) + 1,
            ]);
            $lane->forceFill(['brand_id' => $checkpoint->brand_id])->save();

            return $lane;
        });
    }
}
