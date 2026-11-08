<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Analytics\AnalyticsSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Data\UpdateBrandAnalyticsData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Brand;

/**
 * Sets (or clears) the brand's Plausible site (#90, D-ANA-01, ADR-0101). The
 * id is public, so the audit entry names it; what the instance does with it
 * is `AnalyticsSettings`' business. Under the brand-settings right
 * (`platform.manage-brands`), like the rest of the brand's identity.
 *
 * Setting an id on a deployment that has no Plausible instance configured is
 * refused rather than stored silently: the console shows the field only when
 * the instance is configured, and an API caller gets the same answer.
 */
final class UpdateBrandAnalytics implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBrands;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(private readonly AnalyticsSettings $settings) {}

    public function handle(Brand $brand, UpdateBrandAnalyticsData $data): Brand
    {
        $scriptId = $data->scriptId === null || trim($data->scriptId) === '' ? null : trim($data->scriptId);

        if ($scriptId !== null && ! AnalyticsSettings::isValidScriptId($scriptId)) {
            throw ValidationException::withMessages(['scriptId' => __('The script id looks like pa-… and is the file name of the tracker the Plausible dashboard issues.')]);
        }

        if ($scriptId !== null && $this->settings->instanceUrl() === null) {
            throw ValidationException::withMessages(['scriptId' => __('This installation has no Plausible instance configured.')]);
        }

        return DB::transaction(function () use ($brand, $scriptId): Brand {
            $before = $brand->analytics_script_id;

            // `forceFill`: the column is not mass-assignable, and the `saved`
            // hook that bumps the brand caches (and with them the guest page
            // cache's key) still fires.
            $brand->forceFill(['analytics_script_id' => $scriptId])->save();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.brand-analytics-saved', (string) $brand->getKey(), (string) $brand->getKey(), [
                'from' => $before,
                'to' => $scriptId,
            ]));

            return $brand->refresh();
        });
    }
}
