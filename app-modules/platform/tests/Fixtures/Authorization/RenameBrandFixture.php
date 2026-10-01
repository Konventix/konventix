<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Authorization;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

final class RenameBrandFixture implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageBrands;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $arguments[1] !== 'forbidden-name';
    }

    public function handle(Brand $brand, string $name): Brand
    {
        $brand->forceFill(['name' => $name])->save();

        return $brand;
    }
}
