<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Support\Carbon;

/**
 * What one token request carries from the grant it redeems to the token it
 * issues: when the person consented to the grant. Bound `scoped`, so an Octane
 * worker never hands one request's value to the next.
 */
final class GrantContext
{
    public ?Carbon $startedAt = null;
}
