<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Bounces\OperatorBounceMailboxSettings;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The operator's bounce mailbox page (#562 §8.3): the console row's values
 * (null = the environment decides), where each value in effect comes from,
 * the environment's values as placeholders, whether a console password is
 * stored and whether the mailbox is complete. Never a password.
 */
#[TypeScript]
final class OperatorBounceMailboxData extends Data
{
    private const array FIELDS = [
        'address' => 'bounce_address',
        'verp' => 'bounce_verp',
        'imapHost' => 'bounce_imap_host',
        'imapPort' => 'bounce_imap_port',
        'imapEncryption' => 'bounce_imap_encryption',
        'imapUsername' => 'bounce_imap_username',
        'imapPassword' => 'bounce_imap_password',
        'imapFolder' => 'bounce_imap_folder',
    ];

    /**
     * @param  array<string, string>  $sources  form field => `SettingSource` value
     * @param  array<string, string|int|bool|null>  $defaults  form field => environment value (no password)
     */
    public function __construct(
        public readonly ?string $address,
        public readonly ?bool $verp,
        public readonly ?string $imapHost,
        public readonly ?int $imapPort,
        public readonly ?string $imapEncryption,
        public readonly ?string $imapUsername,
        public readonly ?string $imapFolder,
        public readonly bool $hasDatabasePassword,
        public readonly array $sources,
        public readonly array $defaults,
        public readonly bool $configured,
    ) {}

    public static function ofSettings(OperatorBounceMailboxSettings $settings): self
    {
        $sources = [];
        $defaults = [];

        foreach (self::FIELDS as $field => $column) {
            $sources[$field] = $settings->source($column)->value;

            if ($field !== 'imapPassword') {
                $value = $settings->configValue($column);
                $defaults[$field] = (is_string($value) || is_int($value) || is_bool($value)) && $value !== '' ? $value : null;
            }
        }

        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? $value : null;

        return new self(
            address: $text($settings->rowValue('bounce_address')),
            verp: is_bool($settings->rowValue('bounce_verp')) ? $settings->rowValue('bounce_verp') : null,
            imapHost: $text($settings->rowValue('bounce_imap_host')),
            imapPort: is_int($settings->rowValue('bounce_imap_port')) ? $settings->rowValue('bounce_imap_port') : null,
            imapEncryption: $text($settings->rowValue('bounce_imap_encryption')),
            imapUsername: $text($settings->rowValue('bounce_imap_username')),
            imapFolder: $text($settings->rowValue('bounce_imap_folder')),
            hasDatabasePassword: $settings->hasDatabasePassword(),
            sources: $sources,
            defaults: $defaults,
            configured: $settings->configured(),
        );
    }
}
