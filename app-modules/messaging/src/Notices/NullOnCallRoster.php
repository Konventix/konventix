<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use Konventix\Messaging\Contracts\OnCallRoster;

/**
 * The roster before there is one (#649 AP3): nobody is ever on call, so a
 * stage that names the roster is a gap (D-NTF-11). AP6 binds the real plan.
 */
final class NullOnCallRoster implements OnCallRoster
{
    public function usersOnCall(string $operatorId, CarbonImmutable $at): array
    {
        return [];
    }
}
