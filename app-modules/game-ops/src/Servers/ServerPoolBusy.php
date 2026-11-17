<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Illuminate\Validation\ValidationException;

/**
 * Every server a pool offers for the match is taken (A5, #783): the
 * catalogue has no free server for it right now. A validation error on
 * purpose: the desk and the token API answer it like any refused request,
 * and the lead tick, which asks again every minute, treats it as "not yet".
 * Raised before anything changed, so the session stays as it was.
 */
final class ServerPoolBusy extends ValidationException
{
    public static function forMatch(): self
    {
        /** @var self */
        return self::withMessages([
            'server' => __('No free server in the catalogue right now. The match waits for one.'),
        ]);
    }
}
