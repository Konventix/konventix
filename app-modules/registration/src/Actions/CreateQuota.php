<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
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
 * Creates a quota. `consumed` starts at zero and is only ever moved by the
 * registration Actions under a row lock (SPEC.md "Owns" — `Quota`).
 *
 * `brand_id` is force-filled from the caller: the operator console creates
 * quotas for a brand it is not resolved into (ADR-0029).
 */
final class CreateQuota implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageQuotas;
    }

    /**
     * Addendum §2.2: the brand the quota is created for must be in the console scope — for a token,
     * `ResolveApiBrand` already refused a brand outside it.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $arguments['brandId'] ?? $arguments[0] ?? null;

        return is_string($brandId) && $this->mayActOnBrand($actor, $brandId);
    }

    public function handle(string $brandId, QuotaData $data): Quota
    {
        return DB::transaction(function () use ($brandId, $data): Quota {
            $quota = new Quota([
                'name' => $data->name,
                'resource_type_id' => $data->resourceTypeId,
                'capacity' => $data->capacity,
                'consumed' => 0,
            ]);

            $quota->forceFill(['brand_id' => $brandId])->save();

            AfterCommit::dispatch(new RegistrationActionRecorded('registration.quota-created', (string) $quota->getKey(), $brandId, ['name' => $quota->name, 'capacity' => $quota->capacity]));

            return $quota;
        });
    }
}
