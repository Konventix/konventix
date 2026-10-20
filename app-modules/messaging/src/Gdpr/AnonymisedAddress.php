<?php

declare(strict_types=1);

namespace Konventix\Messaging\Gdpr;

/**
 * The placeholder an erasure writes over an address in Messaging
 * (`anonymized-<key>@invalid`), in one place: `MessagingGdprHandler` writes
 * it, and the bounce pipeline (#562) recognises it, so a bounce that arrives
 * after an erasure brings nothing of the person back.
 */
final class AnonymisedAddress
{
    /** For an account: keyed by its id. */
    public static function forAccount(string $userId): string
    {
        return 'anonymized-'.$userId.'@invalid';
    }

    /** For an address without an account: keyed by a hash of the address. */
    public static function forAddress(string $email): string
    {
        return 'anonymized-'.md5($email).'@invalid';
    }

    public static function matches(?string $email): bool
    {
        return $email !== null && preg_match('/^anonymized-[^@\s]+@invalid$/', $email) === 1;
    }
}
