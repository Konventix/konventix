<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use JsonSerializable;
use LogicException;
use SensitiveParameter;
use WeakMap;

/**
 * One complete bounce mailbox (#562 §5.1): the address the envelope sender
 * uses and the IMAP account the collector reads. `owner` is `operator` or
 * the brand id, `label` is `operator` or the brand slug (metrics, logs),
 * `key` identifies the server account so two configurations pointing at the
 * same mailbox are collected once. It carries a password: never serialised,
 * never dumped, never sent to a page or a log. The password is not a
 * property at all but an entry of a weak map keyed by the instance (gone
 * with it), so `json_encode`, an array cast, `var_export` and `print_r` see
 * nothing of it; `password()` is the one way out.
 */
final class BounceMailbox implements JsonSerializable
{
    public const string OPERATOR = 'operator';

    public readonly string $key;

    /** @var WeakMap<self, string>|null */
    private static ?WeakMap $passwords = null;

    public function __construct(
        public readonly string $owner,
        public readonly string $label,
        public readonly string $address,
        public readonly bool $verp,
        public readonly string $host,
        public readonly int $port,
        public readonly string $encryption,
        public readonly string $username,
        #[SensitiveParameter] string $password,
        public readonly string $folder,
    ) {
        $this->key = hash('sha256', mb_strtolower($host).'|'.$port.'|'.mb_strtolower($username).'|'.$folder);
        self::passwords()[$this] = $password;
    }

    public function password(): string
    {
        return self::passwords()[$this] ?? throw new LogicException('This bounce mailbox has no password (a clone?).');
    }

    /**
     * @return WeakMap<self, string>
     */
    private static function passwords(): WeakMap
    {
        /** @var WeakMap<self, string> */
        return self::$passwords ??= new WeakMap;
    }

    /**
     * A complete mailbox from a configuration in the shape of
     * `messaging_brand_settings.bounce`, or null (D10: address, host,
     * username and password must all resolve, the address a plain ASCII
     * e-mail address — anything else fails every send at the transport; D21:
     * `ssl` or `starttls`, and `none` only with APP_ENV=local).
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config, string $owner, string $label): ?self
    {
        $text = static fn (string $key): ?string => is_string($config[$key] ?? null) && trim($config[$key]) !== '' ? trim($config[$key]) : null;
        $address = $text('address');
        $host = $text('imap_host');
        $username = $text('imap_username');
        $password = is_string($config['imap_password'] ?? null) && trim($config['imap_password']) !== '' ? $config['imap_password'] : null;
        $encryption = strtolower($text('imap_encryption') ?? 'ssl');
        $port = (int) ($config['imap_port'] ?? 993);

        if ($address === null || ! self::isAsciiAddress($address) || $host === null || $username === null || $password === null || ! self::encryptionAllowed($encryption)) {
            return null;
        }

        return new self(
            owner: $owner,
            label: $label,
            address: $address,
            verp: filter_var($config['verp'] ?? true, FILTER_VALIDATE_BOOL),
            host: $host,
            port: $port > 0 && $port <= 65535 ? $port : 993,
            encryption: $encryption,
            username: $username,
            password: $password,
            folder: $text('imap_folder') ?? 'INBOX',
        );
    }

    public static function encryptionAllowed(string $encryption): bool
    {
        return in_array($encryption, ['ssl', 'starttls'], true)
            || ($encryption === 'none' && app()->environment('local'));
    }

    public static function isAsciiAddress(string $address): bool
    {
        return preg_match('/^[\x21-\x7E]+$/', $address) === 1
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** `operator` or `brand` — the `mailbox` column of a bounce row. */
    public function kind(): string
    {
        return $this->owner === self::OPERATOR ? 'operator' : 'brand';
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A bounce mailbox carries a password and is never serialised.');
    }

    /**
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return ['label' => $this->label, 'key' => $this->key];
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['label' => $this->label, 'key' => $this->key];
    }
}
