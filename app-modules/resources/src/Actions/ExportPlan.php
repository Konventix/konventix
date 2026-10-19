<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Plans\PlanCanonicalJson;

/**
 * The plan document in canonical JSON (design §6.4) — the console download,
 * the token API's document and `resources:plan-export` all hand out exactly
 * this string. No geometry is derived here; the document is the export.
 *
 * `view-resources` on the plan's brand (R14, #385): the console used to ask
 * `manage-plans` while the token API asked `view-resources` for the same
 * bytes. Plan geometry carries no personal data.
 */
final class ExportPlan implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Plan $plan): string
    {
        return PlanCanonicalJson::encode($plan->document);
    }
}
