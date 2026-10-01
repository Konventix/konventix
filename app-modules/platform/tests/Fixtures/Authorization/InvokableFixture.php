<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Authorization;

use BackedEnum;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;

final class InvokableFixture implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewBrands;
    }

    public function __invoke(): ?string
    {
        return app(ActorContext::class)->current()?->id;
    }
}
