<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Deletes a door checkpoint (entrance PWA design §4.3) — only while nothing
 * belongs to it. Devices would cascade with it and check-ins would lose their
 * checkpoint (`nullOnDelete`), both of which are history the audit trail
 * needs; so either one refuses the delete. The console checkpoint is never
 * deletable: check-ins written from the console point at it.
 */
final class DeleteCheckpoint implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
    public function handle(Checkpoint $checkpoint): void
    {
        DB::transaction(function () use ($checkpoint): void {
            $locked = Checkpoint::withoutBrandScope()
                ->where('brand_id', $checkpoint->brand_id)
                ->whereKey($checkpoint->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return;
            }

            $inUse = $locked->kind !== CheckpointKind::Door
                || EntranceDevice::withoutBrandScope()->where('brand_id', $locked->brand_id)->where('checkpoint_id', $locked->id)->exists()
                || CheckIn::withoutBrandScope()->where('brand_id', $locked->brand_id)->where('checkpoint_id', $locked->id)->exists();

            // A label station's `checkpoint_id` is `nullOnDelete`: deleting the
            // checkpoint would turn a door printer into an event-wide one and
            // change where labels print. Revoked stations print nothing, so
            // they do not hold the checkpoint.
            if (! $inUse && LabelStation::withoutBrandScope()->where('brand_id', $locked->brand_id)->where('checkpoint_id', $locked->id)->whereNull('revoked_at')->exists()) {
                throw ValidationException::withMessages([
                    'checkpoint' => __('This checkpoint still has label stations, so it cannot be deleted. Move or revoke them first.'),
                ]);
            }

            if ($inUse) {
                throw ValidationException::withMessages([
                    'checkpoint' => __('This checkpoint still has devices or check-ins, so it cannot be deleted.'),
                ]);
            }

            $locked->delete();

            AfterCommit::dispatch(new AdmissionActionRecorded('admission.checkpoint-deleted', $locked->id, $locked->brand_id, [
                'event_id' => $locked->event_id,
                'name' => $locked->name,
            ]));
        });
    }
}
