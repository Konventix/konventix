<?php

declare(strict_types=1);

namespace Konventix\Platform\Features;

use Closure;
use Konventix\Platform\Models\Brand;

/**
 * A settings card a module contributes to the brand edit page that is not
 * tied to a Pennant feature (contrast `BrandFeature::$settingsComponent`,
 * which shows only while its feature is on). `$props` receives the
 * route-bound `Brand` and returns the component's props, or `null` when the
 * viewer may not see the card — the module decides, because the capability
 * is the module's (Commerce's `commerce.manage-brand-settings`, #434).
 * `$component` is a registered Vue component name, resolved by the host
 * page the same way `BrandFeature::$settingsComponent` is.
 */
final readonly class BrandSettingsCard
{
    public function __construct(
        public string $component,
        /** @var Closure(Brand): (array<string, mixed>|null) */
        public Closure $props,
    ) {}
}
