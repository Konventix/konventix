<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Authorization;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;

final class ModelsFixture implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewBrands;
    }

    public function __invoke(Model ...$models): int
    {
        return count($models);
    }
}
