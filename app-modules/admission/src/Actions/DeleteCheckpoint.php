<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;

/**
 * Deletes a door checkpoint (entrance PWA design §4.3) — only while nothing
 * belongs to it. Devices would cascade with it and check-ins would lose their
 * checkpoint (`nullOnDelete`), both of which are history the audit trail
 * needs; so either one refuses the delete. The console checkpoint is never
 * deletable: check-ins written from the console point at it.
 */
final class DeleteCheckpoint
{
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

            if ($inUse) {
                throw ValidationException::withMessages([
                    'checkpoint' => __('This checkpoint still has devices or check-ins, so it cannot be deleted.'),
                ]);
            }

            $locked->delete();
        });
    }
}
