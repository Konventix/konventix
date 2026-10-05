<?php

declare(strict_types=1);

namespace Konventix\Community\Profiles;

use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Which brands a console moderator reaches (#110): the brands in the console
 * scope where Community is on. A block is per brand, so the moderator's
 * authority is exactly the brand the block names.
 */
final class ModerationReach
{
    /**
     * @return list<string>|null null when no console scope is resolved (a system caller)
     */
    public function brandIds(): ?array
    {
        $scope = app(ConsoleScope::class);

        if (! $scope->isResolved()) {
            return null;
        }

        $gate = app(ModuleGate::class);

        return array_values(array_filter(
            $scope->brandIds(),
            static fn (string $brandId): bool => $gate->isActiveForBrand('community', $brandId),
        ));
    }

    public function allows(string $brandId): bool
    {
        $reach = $this->brandIds();

        return $reach === null || in_array($brandId, $reach, true);
    }
}
