<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use BackedEnum;

/**
 * R7 (ADR-0015 step 2): an inner Action that no user may dispatch on its
 * own. Several operations with different capabilities share it — a person
 * submitting, an organiser approving, a payment landing — so no single
 * capability describes it; it declares the participant capability and admits
 * only a named system actor. Its outer Actions keep calling it with
 * `->handle()` (no check there, by design: they were authorized themselves),
 * and listeners and commands dispatch it as their `Actor::system('<module>:<what>')`.
 *
 * The using class still declares `implements AuthorizesRows, AuthorizingAction`
 * itself: the architecture guard reads the `implements` clause.
 */
// @phpstan-ignore trait.unused
trait SystemOnly
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }
}
