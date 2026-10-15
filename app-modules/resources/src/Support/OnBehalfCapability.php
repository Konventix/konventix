<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Permissions\PermissionHolders;
use Konventix\Resources\Enums\Permission;

/**
 * Whether an account may act on behalf of a registration on a brand.
 *
 * Capabilities live on two teams: the brand's own (a brand's seating desk)
 * and the brand's operator (the console's operator admins, whose roles are
 * keyed to the operator id). The console authorises through its Gate on
 * either; the Actions re-check here so the CLI-less path stays closed to
 * everyone else.
 */
final class OnBehalfCapability
{
    public function __construct(private readonly PermissionHolders $holders) {}

    public function holds(string $brandId, string $userId, Permission $permission): bool
    {
        if (in_array($userId, $this->holders->userIdsWithPermission($brandId, $permission->value), true)) {
            return true;
        }

        $operatorId = Brand::query()->withoutGlobalScopes()->whereKey($brandId)->value('operator_id');

        return $operatorId !== null
            && in_array($userId, $this->holders->userIdsWithPermission((string) $operatorId, $permission->value), true);
    }
}
