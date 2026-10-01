<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A read (ADR-0015 "Reads — Query objects"): the capability is checked once,
 * the returned builder's scope is the row-level authorization.
 *
 * @template TModel of Model
 */
interface Query
{
    public static function capability(): BackedEnum;

    /**
     * @return Builder<TModel>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder;
}
