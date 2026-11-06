<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Registration\Actions\Concerns\SyncsTypeQuotas;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Events\RegistrationActionRecorded;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;

/**
 * The quota-side view of the type↔quota pivot: "these types draw on this
 * quota". Each type keeps its other quotas; the pivot write goes through the
 * same SyncsTypeQuotas the type editor uses (ADR-0005).
 */
final class LinkQuotaToTypes implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use SyncsTypeQuotas;

    public static function capability(): BackedEnum
    {
        return Permission::ManageQuotas;
    }

    /** Addendum §2.2: the quota's brand must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @param  list<string>  $typeIds
     */
    public function handle(Quota $quota, array $typeIds): Quota
    {
        return DB::transaction(function () use ($quota, $typeIds): Quota {
            // Lock order: quota, then types by id. The type editor locks the
            // type row too (SyncsTypeQuotas), so both paths serialise on the
            // type and no pivot read below can go stale before its sync.
            Quota::withoutBrandScope()->whereKey($quota->getKey())->lockForUpdate()->firstOrFail();

            $current = DB::table('registration_type_quota')->where('quota_id', $quota->id)->pluck('registration_type_id')->map(fn ($id) => (string) $id)->all();
            $affected = array_values(array_unique([...$current, ...$typeIds]));
            sort($affected);

            $types = RegistrationType::withoutBrandScope()
                ->where('brand_id', $quota->brand_id)
                ->whereKey($affected)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($affected as $typeId) {
                $type = $types->get($typeId) ?? throw (new ModelNotFoundException)->setModel(RegistrationType::class, [$typeId]);
                $others = array_values(DB::table('registration_type_quota')->where('registration_type_id', $typeId)->where('quota_id', '!=', $quota->id)->pluck('quota_id')->map(fn ($id) => (string) $id)->all());
                if (in_array($typeId, $typeIds, true)) {
                    $others[] = (string) $quota->getKey();
                }

                $this->syncQuotas($type, $others);
            }

            AfterCommit::dispatch(new RegistrationActionRecorded('registration.quota-types-linked', (string) $quota->getKey(), $quota->brand_id, ['type_ids' => implode(',', $typeIds)]));

            // The types it now covers ride along (addendum §2.3: the
            // post-write read belongs to the result, not the controller),
            // escaped per relation so the result is whole on any host.
            return $quota->refresh()->load([
                'registrationTypes' => fn ($query) => $query->withoutGlobalScope(BrandScope::class),
            ]);
        });
    }
}
