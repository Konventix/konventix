<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Konventix\Platform\Enums\InteractionKind;

/**
 * Optional: a subject type that only offers some interactions on the subject itself (a shoutbox message is reported, never liked or commented). Without it every kind is allowed. Reactions and reports on *comments* follow from comments existing.
 */
interface LimitsInteractions
{
    public function allows(InteractionKind $kind): bool;
}
