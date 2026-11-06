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
 * **`$repeatable`** says whether finding the same key again is legitimate. A
 * business event with its own replay guard (a registration reduction, which a
 * queued listener retries) is repeatable: the second ask passes uncharged. A
 * movement keyed only by what it looks like (two identical partial refunds
 * look the same) is not: its key may belong to a refund that is still in
 * flight or whose outcome is unknown, so a second ask is refused instead of
 * passing for free.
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
        public bool $repeatable = false,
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
