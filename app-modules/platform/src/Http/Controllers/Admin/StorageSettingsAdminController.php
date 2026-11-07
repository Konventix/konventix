<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\UpdateBrandStorageSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\BrandStorageSettingsData;
use Konventix\Platform\Data\StorageBrandRowData;
use Konventix\Platform\Data\StorageSettingsViewData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\StorageBrandsQuery;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Storage\StorageSettingsReader;

/**
 * Operator console: which brands keep their media in their own bucket
 * (ADR-0043 point 6), mirroring the per-brand mail transport screen
 * (ADR-0028). Route middleware already requires the admin host, auth and
 * `platform.access-admin`; every operation here additionally requires
 * `platform.manage-storage-settings`.
 *
 * A brand without a row uses the deployment's media disk — the normal case,
 * shown as such rather than as something missing.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class StorageSettingsAdminController
{
    public function index(DiskResolver $disks, ConsoleSelection $selection, ActionDispatcher $dispatcher, StorageSettingsReader $reader): Response
    {
        $brands = $dispatcher->query(StorageBrandsQuery::class)->get();
        $settings = $reader->settingsByBrand();

        return Inertia::render('admin/storage-settings/Index', [
            'deploymentDisk' => (string) config('filesystems.media_disk', 'media'),
            // D-SEL-01: one record per brand, so the selection preselects (the
            // selected brand's row comes first) instead of filtering.
            'selectedBrandId' => $selection->brandId(),
            'brands' => StorageBrandRowData::ofBrands($selection->selectedFirst($brands), $settings, $disks, $reader),
        ]);
    }

    public function edit(Brand $brand, ActionDispatcher $dispatcher, StorageSettingsReader $reader): Response
    {
        $brand = $this->brand($dispatcher, $brand);
        $settings = $reader->settingFor((string) $brand->getKey());

        return Inertia::render('admin/storage-settings/Edit', [
            'brand' => ['id' => (string) $brand->getKey(), 'name' => $brand->name],
            'itemsInOwnBucket' => $reader->itemsOnOwnBucket((string) $brand->getKey()),
            'settings' => StorageSettingsViewData::ofSetting($settings),
        ]);
    }

    public function update(Brand $brand, BrandStorageSettingsData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $this->brand($dispatcher, $brand);

        $dispatcher->dispatch(UpdateBrandStorageSettings::class, (string) $brand->getKey(), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Storage settings saved.')]);

        return to_route('admin.storage-settings.edit', $brand);
    }

    private function brand(ActionDispatcher $dispatcher, Brand $brand): Brand
    {
        return $dispatcher->query(StorageBrandsQuery::class)->whereKey($brand->getKey())->firstOrFail();
    }
}
