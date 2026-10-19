<?php

declare(strict_types=1);

/**
 * Step-5 R57: Platform's services, readers and provisioning steps are not
 * operations performed for an actor, so they live outside `src/Actions` and
 * guard rule 1 ("every class in src/Actions is an AuthorizingAction") holds
 * for Platform without exceptions. Names are unchanged; only the namespace
 * moved.
 */
it('keeps the platform services out of src/Actions', function (string $old, string $new): void {
    expect(class_exists($old))->toBeFalse("{$old} still exists")
        ->and(class_exists($new))->toBeTrue("{$new} is missing");
})->with([
    'media upload' => ['Konventix\Platform\Actions\StoreMediaUpload', 'Konventix\Platform\Media\StoreMediaUpload'],
    'stylesheet compile' => ['Konventix\Platform\Actions\CompileThemeStylesheet', 'Konventix\Platform\Theming\CompileThemeStylesheet'],
    'brand theme provisioning' => ['Konventix\Platform\Actions\EnsureBrandTheme', 'Konventix\Platform\Theming\EnsureBrandTheme'],
    'catalogue export' => ['Konventix\Platform\Actions\ExportTheme', 'Konventix\Platform\Theming\ExportTheme'],
    'brand export' => ['Konventix\Platform\Actions\ExportBrandTheme', 'Konventix\Platform\Theming\ExportBrandTheme'],
    'default roles' => ['Konventix\Platform\Actions\MaterializeDefaultRoles', 'Konventix\Platform\Permissions\MaterializeDefaultRoles'],
    'operator admin role' => ['Konventix\Platform\Actions\MaterializeOperatorAdminRole', 'Konventix\Platform\Permissions\MaterializeOperatorAdminRole'],
]);
