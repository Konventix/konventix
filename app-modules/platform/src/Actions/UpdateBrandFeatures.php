<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Konventix\Platform\Models\Brand;
use Laravel\Pennant\Feature;

/**
 * Sets which per-brand features (ADR-0047) are active for one brand —
 * mirrors `UpdateBrandModules`, keyed by feature name instead of module.
 * Unknown names are ignored, not errors, so a stale or forged form changes
 * nothing it should not.
 */
final class UpdateBrandFeatures implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function __construct(private readonly BrandFeatureRegistry $registry) {}

    /**
     * @param  array<string, bool>  $features  feature name => active
     */
    public function handle(Brand $brand, array $features): void
    {
        $known = collect($this->registry->all())->pluck('name')->all();
        $on = [];
        $off = [];

        foreach ($features as $name => $active) {
            if (! in_array($name, $known, true)) {
                continue;
            }

            if ($active) {
                Feature::for($brand)->activate($name);
                $on[] = $name;
            } else {
                Feature::for($brand)->deactivate($name);
                $off[] = $name;
            }
        }

        AfterCommit::dispatch(new PlatformActionRecorded('platform.brand-features-switched', (string) $brand->getKey(), (string) $brand->getKey(), [
            'on' => implode(',', $on),
            'off' => implode(',', $off),
        ]));
    }
}
