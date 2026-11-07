<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\UpdateBrandStorageSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformStorageSettingsData;
use Konventix\Platform\Data\Api\PlatformStorageSettingsInput;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Queries\StorageBrandsQuery;
use Konventix\Platform\Storage\StorageSettingsReader;

/**
 * A brand's own object storage through the token API (#741), API-only, over the
 * console's `StorageBrandsQuery` and `UpdateBrandStorageSettings`
 * (`platform.manage-storage-settings`, operator-only). The secret access key can
 * be set and is never returned: no answer, log, audit entry or error carries it.
 * The Action does exactly what the console's save does: it writes the row, and
 * contacts nothing (so a dry run is honest), and clearing is refused while
 * files still live in the brand's bucket.
 */
final class StorageSettingsController
{
    #[Endpoint(summary: 'Show a brand\'s own storage settings; the secret is never returned, only whether one is set')]
    #[Returns(data: PlatformStorageSettingsData::class)]
    public function show(Request $request, ActionDispatcher $dispatcher, StorageSettingsReader $reader): JsonResponse
    {
        return response()->json(['data' => $this->data($this->brand($request, $dispatcher), $reader)->toArray()]);
    }

    #[Endpoint(summary: 'Set or clear a brand\'s own storage; a null secretAccessKey keeps the stored one', errors: ['validation_failed'], request: PlatformStorageSettingsInput::class)]
    #[Returns(data: PlatformStorageSettingsData::class)]
    public function update(Request $request, ActionDispatcher $dispatcher, StorageSettingsReader $reader): JsonResponse
    {
        $brand = $this->brand($request, $dispatcher);
        $input = PlatformStorageSettingsInput::validateAndCreate($request->all());

        $dispatcher->dispatch(UpdateBrandStorageSettings::class, (string) $brand->getKey(), $input->toSettings());

        return response()->json(['data' => $this->data($brand, $reader)->toArray()]);
    }

    private function data(Brand $brand, StorageSettingsReader $reader): PlatformStorageSettingsData
    {
        return PlatformStorageSettingsData::ofSetting(
            $reader->settingFor((string) $brand->getKey()),
            $reader->itemsOnOwnBucket((string) $brand->getKey()),
        );
    }

    private function brand(Request $request, ActionDispatcher $dispatcher): Brand
    {
        return $dispatcher->query(StorageBrandsQuery::class)->whereKey($request->attributes->get('brand')->getKey())->firstOrFail();
    }
}
