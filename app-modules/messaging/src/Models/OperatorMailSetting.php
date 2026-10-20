<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Messaging\Database\Factories\OperatorMailSettingFactory;

/**
 * The console's overrides of the operator's bounce mailbox (#562 D9): one
 * row per instance, every column nullable — null means "the environment
 * decides" (`Bounces\OperatorBounceMailboxSettings`). The IMAP password is
 * `encrypted` and hidden from serialisation; pages learn whether it is set,
 * never what it is. Not brand-owned.
 *
 * @property string $id
 * @property string|null $bounce_address
 * @property bool|null $bounce_verp
 * @property string|null $bounce_imap_host
 * @property int|null $bounce_imap_port
 * @property string|null $bounce_imap_encryption
 * @property string|null $bounce_imap_username
 * @property string|null $bounce_imap_password
 * @property string|null $bounce_imap_folder
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OperatorMailSetting extends Model
{
    /** @use HasFactory<OperatorMailSettingFactory> */
    use HasFactory, HasUlids;

    protected $table = 'messaging_operator_mail_settings';

    protected $fillable = [
        'bounce_address',
        'bounce_verp',
        'bounce_imap_host',
        'bounce_imap_port',
        'bounce_imap_encryption',
        'bounce_imap_username',
        'bounce_imap_password',
        'bounce_imap_folder',
    ];

    /**
     * The cast decrypts on read; any `toArray()` would otherwise hand the
     * password over in cleartext.
     *
     * @var list<string>
     */
    protected $hidden = ['bounce_imap_password'];

    /** The instance's row, or null when nobody saved anything. */
    public static function current(): ?self
    {
        return self::query()->orderBy('created_at')->orderBy('id')->first();
    }

    /** The row to write into: the existing one, or an unsaved new one. */
    public static function instance(): self
    {
        return self::current() ?? new self;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bounce_verp' => 'boolean',
            'bounce_imap_port' => 'integer',
            'bounce_imap_password' => 'encrypted',
        ];
    }

    protected static function newFactory(): OperatorMailSettingFactory
    {
        return OperatorMailSettingFactory::new();
    }
}
