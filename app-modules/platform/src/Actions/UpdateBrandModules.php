<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;
use Laravel\Pennant\Feature;

/**
 * Sets which gateable modules are active for one brand (ADR-0003) — the
 * data behind all four enforcement points (routes, nav, slots, listeners).
 * Kernel and Core modules are always on and cannot appear here; unknown or
 * non-gateable keys are ignored, not errors, so a stale or forged form
 * changes nothing it should not.
 */
final class UpdateBrandModules implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageModuleActivation;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(
        private readonly ModuleGate $gate,
        private readonly MaterializeDefaultRoles $materialize,
    ) {}

    /**
     * @param  array<string, bool>  $modules  module name => active
     */
    public function handle(Brand $brand, array $modules): void
    {
        $gateable = $this->gate->gateableModuleNames();
        $on = [];
        $off = [];

        foreach ($modules as $module => $active) {
            if (! in_array($module, $gateable, true)) {
                continue;
            }

            $feature = $this->gate->featureName($module);

            if ($active) {
                Feature::for($brand)->activate($feature);
                $on[] = $module;
                // A module switched on later gets its roles now, not on the
                // next deploy (ADR-0045, ADR-0003).
                $this->materialize->handle($brand, $module);
            } else {
                Feature::for($brand)->deactivate($feature);
                $off[] = $module;
            }
        }

        AfterCommit::dispatch(new PlatformActionRecorded('platform.brand-modules-switched', (string) $brand->getKey(), (string) $brand->getKey(), [
            'on' => implode(',', $on),
            'off' => implode(',', $off),
        ]));
    }
}
