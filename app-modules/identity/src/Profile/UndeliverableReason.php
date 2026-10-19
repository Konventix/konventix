<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

/**
 * Why an account's address is marked undeliverable (#529). The stored code is
 * what `ClearEmailUndeliverable` compares: a lifted suppression clears a
 * `HardBounce` mark and never an `Operator` one. `HardBounce` is the same
 * string Messaging's suppression carries as its reason code
 * (`RecipientSuppressionAdded::$reasonCode`, a free string there), so
 * Identity names it once on its own side instead of importing anything.
 */
enum UndeliverableReason: string
{
    case HardBounce = 'hard_bounce';
    case Operator = 'operator';
}
