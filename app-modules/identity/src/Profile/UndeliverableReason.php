<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

/**
 * Why an account's address is marked undeliverable (#529). The stored code is
 * what `ClearEmailUndeliverable` compares: a lifted suppression clears a
 * bounce mark and never an `Operator` one. The two bounce cases are the same
 * strings Messaging's suppressions carry as their reason code
 * (`RecipientSuppressionAdded::$reasonCode`, a free string there; Messaging's
 * `Bounces\BounceSuppressionReason`), so Identity names them once on its own
 * side instead of importing anything.
 *
 * #562 (D7): `SoftBounceRepeated` is the third soft bounce for one address
 * within seven days. Both bounce reasons mark and clear alike; every other
 * reason code, present or future, is ignored by the suppression listeners.
 */
enum UndeliverableReason: string
{
    case HardBounce = 'hard_bounce';
    case SoftBounceRepeated = 'soft_bounce_repeated';
    case Operator = 'operator';

    /**
     * The reasons a suppression can carry that mark an account, and that a
     * lifted suppression clears.
     *
     * @return list<self>
     */
    public static function bounceReasons(): array
    {
        return [self::HardBounce, self::SoftBounceRepeated];
    }

    /**
     * @return list<string>
     */
    public static function bounceReasonValues(): array
    {
        return array_map(static fn (self $reason): string => $reason->value, self::bounceReasons());
    }

    /** The bounce reason a suppression's reason code names, or null for any other code. */
    public static function bounceReason(string $code): ?self
    {
        $reason = self::tryFrom($code);

        return $reason !== null && in_array($reason, self::bounceReasons(), true) ? $reason : null;
    }
}
