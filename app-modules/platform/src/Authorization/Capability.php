<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * Capabilities Platform itself defines for ADR-0015 (spec D2, D-CHT-14).
 * `Authenticated` is what a participant operation declares: there is no
 * permission a participant holds, so the capability check only says "a
 * signed-in person" and the Action's `authorize()` (or the Query's `for()`)
 * carries the real rule. Not a spatie permission — `Actor::can()` answers it
 * and `permissions:sync` never sees it.
 */
enum Capability: string
{
    case Authenticated = 'platform.authenticated';
}
