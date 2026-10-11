<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin\Concerns;

use Illuminate\Http\Request;

/**
 * The actor of every console Action: the request's user, never null.
 */
trait ResolvesActor
{
    private static function actor(Request $request): string
    {
        return (string) ($request->user() ?? abort(401))->getAuthIdentifier();
    }
}
