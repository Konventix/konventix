<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * The optional row-level half of an AuthorizingAction: receives exactly the
 * arguments `handle()` will receive.
 */
interface AuthorizesRows
{
    public function authorize(Actor $actor, mixed ...$arguments): bool;
}
