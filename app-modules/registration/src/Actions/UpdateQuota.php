<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Registration\Data\QuotaData;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Events\RegistrationActionRecorded;
use Konventix\Registration\Models\Quota;

/**
 * Renames a quota or moves its capacity.
 *
 * Capacity may not drop below what is already consumed: those registrations
 * exist and were accepted against this quota, and a negative remainder would
 * either have to un-accept someone or quietly become a lie the waitlist then
 * reasons about. Raising capacity is always allowed — and is what an
 * organizer opening more places actually wants, since `QuotaReleased` only
 * fires on release, so the waitlist is drained by
 * `PromoteFromWaitlist` on the next release rather than by this edit.
 */
final class UpdateQuota implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageQuotas;
    }

    /** Addendum §2.2: the quota's brand must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Quota $quota, QuotaData $data): Quota
    {
        return DB::transaction(function () use ($quota, $data): Quota {
            /** @var Quota $locked */
            $locked = Quota::withoutBrandScope()->lockForUpdate()->findOrFail($quota->getKey());

            if ($data->capacity < $locked->consumed) {
                throw ValidationException::withMessages([
                    'capacity' => __('Capacity cannot go below the :consumed places already taken.', [
                        'consumed' => $locked->consumed,
                    ]),
                ]);
            }

            $locked->forceFill([
                'name' => $data->name,
                'resource_type_id' => $data->resourceTypeId,
                'capacity' => $data->capacity,
            ])->save();

            AfterCommit::dispatch(new RegistrationActionRecorded('registration.quota-updated', (string) $locked->getKey(), $locked->brand_id, ['name' => $locked->name, 'capacity' => $locked->capacity]));

            return $locked->refresh();
        });
    }
}
