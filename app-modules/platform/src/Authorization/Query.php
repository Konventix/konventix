<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A read (ADR-0015 "Reads — Query objects"): the capability is checked once,
 * the returned builder's scope is the row-level authorization.
 */
interface Query
{
    public static function capability(): BackedEnum;

    /**
     * @return Builder<Model>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder;
}
