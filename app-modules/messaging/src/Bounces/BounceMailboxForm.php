<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Validation\ValidationException;
use Konventix\Messaging\Data\BounceMailboxFormData;
use Konventix\Messaging\Models\BrandMailSettings;

/**
 * What a submitted bounce mailbox must satisfy beyond its field rules
 * (#562 §8.3): a complete mailbox (D10), the stored password reused only for
 * the same server and username (D11), and room for the VERP token in the
 * local part. Errors are field errors under `$prefix` (`bounce.` for the
 * brand form, none for the operator form and the test endpoints).
 */
final class BounceMailboxForm
{
    /**
     * @return list<string>
     */
    public static function encryptions(): array
    {
        return app()->environment('local') ? ['ssl', 'starttls', 'none'] : ['ssl', 'starttls'];
    }

    /**
     * The brand's `bounce` array to store, or null: no own transport, the
     * toggle off, or nothing submitted (D10 — the stored password goes too).
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public static function brandConfig(bool $useCustomTransport, bool $useBounceMailbox, ?BounceMailboxFormData $data, ?array $stored, string $prefix = 'bounce.'): ?array
    {
        if (! $useCustomTransport || ! $useBounceMailbox) {
            return null;
        }

        if ($data === null) {
            throw ValidationException::withMessages([$prefix.'address' => __('Required for the bounce mailbox.')]);
        }

        return self::complete($data, $stored, $prefix);
    }

    /**
     * A complete configuration in the stored shape.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function complete(BounceMailboxFormData $data, ?array $stored, string $prefix): array
    {
        $missing = [];

        foreach (['address' => $data->address, 'imapHost' => $data->imapHost, 'imapUsername' => $data->imapUsername] as $field => $value) {
            if (self::blank($value)) {
                $missing[$prefix.$field] = __('Required for the bounce mailbox.');
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        $verp = $data->verp ?? true;
        self::assertVerpFits(trim((string) $data->address), $verp, $prefix.'address');

        $password = self::password(
            $data->imapPassword,
            $data->imapHost,
            $data->imapUsername,
            $stored['imap_password'] ?? null,
            $stored['imap_host'] ?? null,
            $stored['imap_username'] ?? null,
            $prefix.'imapPassword',
        );

        if ($password === null) {
            throw ValidationException::withMessages([$prefix.'imapPassword' => __('Enter the IMAP password.')]);
        }

        return [
            'address' => trim((string) $data->address),
            'verp' => $verp,
            'imap_host' => trim((string) $data->imapHost),
            'imap_port' => $data->imapPort ?? 993,
            'imap_encryption' => $data->imapEncryption ?? 'ssl',
            'imap_username' => trim((string) $data->imapUsername),
            'imap_password' => $password,
            'imap_folder' => self::blank($data->imapFolder) ? 'INBOX' : trim((string) $data->imapFolder),
        ];
    }

    /**
     * D11: the typed password, else the stored one — but only for the server
     * and username it was entered for. Null when there is none.
     *
     * @throws ValidationException
     */
    public static function password(?string $typed, ?string $host, ?string $username, mixed $storedPassword, mixed $storedHost, mixed $storedUsername, string $errorKey): ?string
    {
        if (! self::blank($typed)) {
            return (string) $typed;
        }

        if (! is_string($storedPassword) || $storedPassword === '') {
            return null;
        }

        $sameHost = mb_strtolower(trim((string) $host)) === mb_strtolower(trim(is_string($storedHost) ? $storedHost : ''));
        $sameUser = trim((string) $username) === trim(is_string($storedUsername) ? $storedUsername : '');

        if (! $sameHost || ! $sameUser) {
            throw ValidationException::withMessages([$errorKey => __('Enter the password again when you change the server or the username.')]);
        }

        return $storedPassword;
    }

    /**
     * @throws ValidationException
     */
    public static function assertVerpFits(string $address, bool $verp, string $errorKey): void
    {
        $at = strrpos($address, '@');

        if ($verp && $at !== false && $at > (int) config('messaging.bounces.max_local_part', 26)) {
            throw ValidationException::withMessages([$errorKey => __('With VERP the part before the @ may be at most 26 characters long.')]);
        }
    }

    /**
     * A brand's stored bounce array; a value that no longer decrypts counts as none.
     *
     * @return array<string, mixed>|null
     */
    public static function storedBounce(?BrandMailSettings $settings): ?array
    {
        try {
            $bounce = $settings?->bounce;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read, behind __get)
            return null;
        }

        return is_array($bounce) ? $bounce : null;
    }

    private static function blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }
}
