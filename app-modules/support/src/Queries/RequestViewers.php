<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Permissions\PermissionHolders;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Listeners\Concerns\ResolvesConsoleFallbacks;

/**
 * Who can open a request filed on a brand - or on the console (D-ESC-09).
 *
 * Capabilities live on two teams: the brand's own (a brand desk) and the
 * brand's operator (the console's Operator Admin, whose roles are teamed on
 * the operator id, `MaterializeOperatorAdminRole`). The inbox shows a brand's
 * requests to either. A console filing has no brand, so the console's own
 * gate answers (`platform.access-admin`) - a brand desk cannot read it.
 */
final class RequestViewers
{
    use ResolvesConsoleFallbacks;

    public function __construct(
        private readonly PermissionHolders $holders,
        private readonly TriageHolders $triageHolders,
    ) {}

    /**
     * @return list<string>
     */
    public function forBrand(?string $brandId): array
    {
        if ($brandId === null) {
            $operatorId = $this->consoleOperatorId();

            return $operatorId === null ? [] : $this->triageHolders->forOperator($operatorId);
        }

        $ids = $this->holders->userIdsWithPermission($brandId, Permission::ViewRequests->value);
        $operatorId = Brand::query()->whereKey($brandId)->value('operator_id');

        if (is_string($operatorId)) {
            $ids = [...$ids, ...$this->holders->userIdsWithPermission($operatorId, Permission::ViewRequests->value)];
        }

        return array_values(array_unique($ids));
    }
}
