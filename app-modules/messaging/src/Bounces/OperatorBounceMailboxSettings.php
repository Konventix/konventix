<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Konventix\Messaging\Enums\SettingSource;
use Konventix\Messaging\Models\OperatorMailSetting;

/**
 * Where each value of the operator's bounce mailbox comes from (#562 A2,
 * the ADR-0083 shape): a non-empty value on the console row wins, otherwise
 * `messaging.bounces.*`. An empty string counts as unset; a stored `false`
 * (VERP off) is a value. A password that no longer decrypts counts as unset.
 *
 * Bound `scoped()`: the row is read at most once per request or job.
 * "Whether, never what": the password is for `mailbox()` only.
 */
final class OperatorBounceMailboxSettings
{
    /** Column on the row ⇒ key under `messaging.bounces`. */
    public const array FIELDS = [
        'bounce_address' => 'address',
        'bounce_verp' => 'verp',
        'bounce_imap_host' => 'imap.host',
        'bounce_imap_port' => 'imap.port',
        'bounce_imap_encryption' => 'imap.encryption',
        'bounce_imap_username' => 'imap.username',
        'bounce_imap_password' => 'imap.password',
        'bounce_imap_folder' => 'imap.folder',
    ];

    private ?OperatorMailSetting $row = null;

    private bool $loaded = false;

    public function __construct(private readonly ConfigRepository $config) {}

    public function row(): ?OperatorMailSetting
    {
        if (! $this->loaded) {
            $this->row = OperatorMailSetting::current();
            $this->loaded = true;
        }

        return $this->row;
    }

    /** Drops the memoised row, so the rest of a request reads what was just written. */
    public function forget(): void
    {
        $this->row = null;
        $this->loaded = false;
    }

    /** The value in effect: the row's when filled, else the configuration's. */
    public function value(string $column): mixed
    {
        $fromRow = $this->rowValue($column);

        return self::filled($fromRow) ? $fromRow : $this->configValue($column);
    }

    public function rowValue(string $column): mixed
    {
        try {
            return $this->row()?->getAttribute($column);
        } catch (DecryptException) {
            return null;
        }
    }

    public function configValue(string $column): mixed
    {
        return $this->config->get('messaging.bounces.'.self::FIELDS[$column]);
    }

    public function source(string $column): SettingSource
    {
        if (self::filled($this->rowValue($column))) {
            return SettingSource::Database;
        }

        return self::filled($this->configValue($column)) ? SettingSource::Environment : SettingSource::None;
    }

    public function hasDatabasePassword(): bool
    {
        return self::filled($this->rowValue('bounce_imap_password'));
    }

    /**
     * The values in effect, in the shape of `messaging_brand_settings.bounce`.
     *
     * @return array<string, mixed>
     */
    public function effective(): array
    {
        $values = [];

        foreach (array_keys(self::FIELDS) as $column) {
            $values[substr($column, strlen('bounce_'))] = $this->value($column);
        }

        return $values;
    }

    public function mailbox(): ?BounceMailbox
    {
        return BounceMailbox::fromConfig($this->effective(), BounceMailbox::OPERATOR, BounceMailbox::OPERATOR);
    }

    public function configured(): bool
    {
        return $this->mailbox() !== null;
    }

    private static function filled(mixed $value): bool
    {
        return $value !== null && ! (is_string($value) && trim($value) === '');
    }
}
