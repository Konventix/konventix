<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Registration\Actions\Concerns\SyncsTypeQuotas;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;

/**
 * The quota-side view of the type↔quota pivot: "these types draw on this
 * quota". Each type keeps its other quotas; the pivot write goes through the
 * same SyncsTypeQuotas the type editor uses (ADR-0005).
 */
final class LinkQuotaToTypes implements AuthorizingAction, DryRunSafe
{
    use SyncsTypeQuotas;

    public static function capability(): BackedEnum
    {
        return Permission::ManageQuotas;
    }

    /**
     * @param  list<string>  $typeIds
     */
    public function handle(Quota $quota, array $typeIds): Quota
    {
        return DB::transaction(function () use ($quota, $typeIds): Quota {
            $current = DB::table('registration_type_quota')->where('quota_id', $quota->id)->pluck('registration_type_id')->map(fn ($id) => (string) $id)->all();

            foreach (array_unique([...$current, ...$typeIds]) as $typeId) {
                $type = RegistrationType::withoutBrandScope()->where('brand_id', $quota->brand_id)->findOrFail($typeId);
                $others = array_values(DB::table('registration_type_quota')->where('registration_type_id', $typeId)->where('quota_id', '!=', $quota->id)->pluck('quota_id')->map(fn ($id) => (string) $id)->all());
                if (in_array($typeId, $typeIds, true)) {
                    $others[] = (string) $quota->getKey();
                }

                $this->syncQuotas($type, $others);
            }

            return $quota->refresh();
        });
    }
}
