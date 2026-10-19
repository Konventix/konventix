<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Actions\Concerns\GuardsResourceTypeIdentity;
use Konventix\Resources\Data\ResourceTypeData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceType;

/**
 * Creates a category (design §4.1) from the console. The brand comes from
 * the request, not from context: the admin host resolves none (ADR-0029),
 * so `brand_id` is force-filled before the save and `BelongsToBrand`'s
 * creating hook finds it already set.
 */
final class CreateResourceType implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsResourceTypeIdentity;

    public static function capability(): BackedEnum
    {
        return Permission::ManageResourceTypes;
    }

    /**
     * The brand the category is created for must lie in the console scope
     * (the token API's brand is fixed by `ResolveApiBrand`; a system actor
     * passes).
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $arguments[0] ?? $arguments['brandId'] ?? null;

        return is_string($brandId) && $this->mayActOnBrand($actor, $brandId);
    }

    public function handle(string $brandId, ResourceTypeData $data): ResourceType
    {
        return DB::transaction(function () use ($brandId, $data): ResourceType {
            $this->guardEvent($brandId, $data->eventId);
            $this->guardSlug($brandId, $data->eventId, $data->slug);

            $type = new ResourceType;
            $type->forceFill([
                'brand_id' => $brandId,
                'event_id' => $data->eventId,
                'name' => $data->name,
                'slug' => $data->slug,
                'mode' => $data->mode,
                'hold_minutes' => $data->holdMinutes,
                'description' => $data->description,
                'token' => $data->token,
                'symbol' => $data->symbol,
                'sort_order' => $data->sortOrder,
                'default_shape' => $data->defaultShape,
            ])->save();

            return $type;
        });
    }
}
