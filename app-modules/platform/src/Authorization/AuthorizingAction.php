<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use BackedEnum;

/**
 * A state change that may only run through the ActionDispatcher (ADR-0015,
 * amended: the behaviour stays in `handle()` — or `__invoke()` where the
 * module's convention is invokable Actions).
 */
interface AuthorizingAction
{
    public static function capability(): BackedEnum;
}
