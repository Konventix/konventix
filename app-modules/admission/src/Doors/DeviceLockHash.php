<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

use SensitiveParameter;

/**
 * The PIN lock's hash (#657, D-LCK-03): PBKDF2-HMAC-SHA256 over the digits,
 * with a random per-device salt, 32 bytes out, salt and hash as hex. The door
 * client verifies with `crypto.subtle` against the very same recipe
 * (`resources/js/entrance/lib/doorLock.ts`); the shared vector file
 * `tests/fixtures/door-lock-vector.json` is what keeps the two sides honest.
 *
 * The count travels with the hash so it can be raised later without breaking
 * devices that already hold an older one. 100 000 rounds stay well under a
 * second on a 2016 tablet (native PBKDF2 there manages a few hundred thousand
 * rounds a second) and cost the server a few tens of milliseconds, once per
 * PIN change.
 *
 * Because the door checks the PIN offline, whoever holds the tablet holds the
 * salt and hash too: with four to eight digits this is a barrier against
 * accidents, not strong security (D-LCK-02). Neither the PIN nor the hash is
 * ever logged or audited.
 */
final class DeviceLockHash
{
    /** @var positive-int */
    public const int ITERATIONS = 100_000;

    public const int MIN_DIGITS = 4;

    public const int MAX_DIGITS = 8;

    /**
     * @return array{salt: string, iterations: positive-int, hash: string}
     */
    public static function make(#[SensitiveParameter] string $pin): array
    {
        $salt = bin2hex(random_bytes(16));

        return [
            'salt' => $salt,
            'iterations' => self::ITERATIONS,
            'hash' => self::derive($pin, $salt, self::ITERATIONS),
        ];
    }

    /**
     * @param  positive-int  $iterations
     */
    public static function derive(#[SensitiveParameter] string $pin, string $saltHex, int $iterations): string
    {
        return bin2hex(hash_pbkdf2('sha256', $pin, (string) hex2bin($saltHex), $iterations, 32, true));
    }
}
