<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\WritesBadgeRules;
use Konventix\Admission\Data\BadgeFieldRulesData;
use Konventix\Admission\Data\BrandBadgeRulesData;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

/**
 * Saves a brand's badge rules (#759, D-BDG-16, D-BDG-18, D-BDG-20): label yes
 * or no, crew's own answer and the label field table, and the A6 badge with its routes. Only the operator may,
 * with the right that edits the brand itself (`platform.manage-brands`), inside
 * the console scope, like the LPPS settings. Saving makes the brand
 * "configured": from then on its rules decide, where before today's behaviour
 * (a label for every holder) applied. Audited with the values.
 */
final class SaveBrandBadgeRules implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use WritesBadgeRules;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBrands;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brand = $arguments[0] ?? null;

        return $brand instanceof Brand && $this->mayActOnBrand($actor, (string) $brand->getKey());
    }

    public function handle(Brand $brand, BrandBadgeRulesData $data): void
    {
        $brandId = (string) $brand->getKey();

        DB::transaction(function () use ($brandId, $data): void {
            $this->putRule($brandId, BadgeRule::BRAND, BadgeRule::keyFor(BadgeRule::BRAND), null, null, $data->labelEnabled, BadgeFieldRulesData::normalize($data->fields), $data->a6);
            $this->putRule($brandId, BadgeRule::CREW, BadgeRule::keyFor(BadgeRule::CREW), null, null, $data->crewLabel, null, $data->crewA6);

            AfterCommit::dispatch(new AdmissionActionRecorded('admission.badge-rules-saved', $brandId, $brandId, [
                'level' => 'brand',
                'label' => $data->labelEnabled,
                'crew_label' => $data->crewLabel,
                'a6' => $data->a6->enabled,
                'a6_routes' => $data->a6->routes === null ? null : implode(',', $data->a6->cleanRoutes() ?? []),
                'crew_a6' => $data->crewA6->enabled,
                'crew_a6_routes' => $data->crewA6->routes === null ? null : implode(',', $data->crewA6->cleanRoutes() ?? []),
                'fields' => implode(',', array_map(
                    static fn (string $key, array $field): string => $key.'='.$field['mode'].($field['mode'] === 'choice' ? ($field['default'] ? '+' : '-') : ''),
                    array_keys(BadgeFieldRulesData::normalize($data->fields)),
                    BadgeFieldRulesData::normalize($data->fields),
                )),
            ]));
        });
    }
}
