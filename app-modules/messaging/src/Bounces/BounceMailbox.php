<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use LogicException;
use SensitiveParameter;

/**
 * One complete bounce mailbox (#562 §5.1): the address the envelope sender
 * uses and the IMAP account the collector reads. `owner` is `operator` or
 * the brand id, `label` is `operator` or the brand slug (metrics, logs),
 * `key` identifies the server account so two configurations pointing at the
 * same mailbox are collected once. It carries a password: never serialised,
 * never dumped, never sent to a page or a log.
 */
final readonly class BounceMailbox
{
    public const string OPERATOR = 'operator';

    public string $key;

    public function __construct(
        public string $owner,
        public string $label,
        public string $address,
        public bool $verp,
        public string $host,
        public int $port,
        public string $encryption,
        public string $username,
        #[SensitiveParameter] public string $password,
        public string $folder,
    ) {
        $this->key = hash('sha256', mb_strtolower($host).'|'.$port.'|'.mb_strtolower($username).'|'.$folder);
    }

    /**
     * A complete mailbox from a configuration in the shape of
     * `messaging_brand_settings.bounce`, or null (D10: address, host,
     * username and password must all resolve; D21: `ssl` or `starttls`, and
     * `none` only with APP_ENV=local).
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

        if ($address === null || ! str_contains($address, '@') || $host === null || $username === null || $password === null || ! self::encryptionAllowed($encryption)) {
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
    public function __debugInfo(): array
    {
        return ['label' => $this->label, 'key' => $this->key];
    }
}
