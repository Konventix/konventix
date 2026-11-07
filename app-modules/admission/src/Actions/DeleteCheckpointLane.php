<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Deletes a lane (#655, D-BDG-13). Its scanners and label stations are not
 * deleted: the foreign keys release them (`lane_id` null), so they fall back
 * to the checkpoint as a whole.
 */
final class DeleteCheckpointLane implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(CheckpointLane $lane): void
    {
        $lane->delete();

        AfterCommit::dispatch(new AdmissionActionRecorded('admission.lane-deleted', $lane->id, $lane->brand_id, [
            'checkpoint_id' => $lane->checkpoint_id,
            'name' => $lane->name,
        ]));
    }
}
