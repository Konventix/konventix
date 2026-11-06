<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

/**
 * Money is a decimal string at every edge and an integer count of cents
 * inside the limit (#743). One place converts, so the console and the Actions
 * agree, and the browser never does arithmetic on money.
 */
final class Cents
{
    /** The pattern a typed amount must match: up to seven digits, a comma or point, up to two decimals. */
    public const string AMOUNT_PATTERN = '/^\d{1,7}([.,]\d{1,2})?$/';

    /** '12,5' and '12.50' are 1250; '' is 0. Assumes the amount passed `AMOUNT_PATTERN`. */
    public static function parse(string $amount): int
    {
        $amount = str_replace(',', '.', trim($amount));

        return is_numeric($amount) ? (int) bcmul($amount, '100', 0) : 0;
    }

    /** 1250 is '12.50'. */
    public static function format(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
