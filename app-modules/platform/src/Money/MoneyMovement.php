<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use InvalidArgumentException;

/**
 * One movement of money an Action wants to make, as the limit sees it.
 *
 * `$key` is what makes a retry the same movement: the ledger keeps one entry
 * per (token, key), so the same refund asked for twice counts once. Build it
 * from what identifies the movement, never from the time or a random value.
 *
 * A key found again and not released is never passed, whatever the movement:
 * it belongs to money that is in flight, unclear, or paid but not recorded, and
 * a finished movement doesn't get this far (its caller's replay guard returns
 * first). Asking the provider again could pay twice.
 *
 * **`$standsAlone`** says whether this is separate money from other movements
 * on the same subject. Two registration reductions on one order are two events
 * and don't hold each other up. A refund keyed by what it looks like may be the
 * same money written differently, so it waits while another movement on the
 * subject is unresolved.
 */
final readonly class MoneyMovement
{
    public function __construct(
        public MoneyActor $actor,
        public int $cents,
        public string $currency,
        public string $action,
        public string $subjectType,
        public string $subjectId,
        public string $key,
        public ?string $brandId = null,
        public bool $standsAlone = false,
    ) {
        if ($cents < 0) {
            throw new InvalidArgumentException('A movement of money cannot be negative.');
        }
    }

    /** '12.50' to 1250. The amounts in Commerce are two-decimal strings. */
    public static function centsOf(string $amount): int
    {
        if (! is_numeric($amount)) {
            throw new InvalidArgumentException("Not an amount: {$amount}");
        }

        return (int) bcmul($amount, '100', 0);
    }
}
