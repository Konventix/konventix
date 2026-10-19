<?php

declare(strict_types=1);

namespace Konventix\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Identity\Database\Factories\ConsoleOidcSettingFactory;

/**
 * The console's overrides for its OIDC sign-in (#534, ADR-0083): one row per
 * instance, every column nullable — null means "the configuration decides".
 * The client secret is `encrypted` (APP_KEY) and hidden from serialisation;
 * the console is told whether it is set, never what it is
 * (`ConsoleSso\ConsoleOidcSettings`).
 *
 * @property string $id
 * @property bool|null $enabled
 * @property bool|null $enforce
 * @property string|null $issuer
 * @property string|null $client_id
 * @property string|null $client_secret
 * @property string|null $scopes
 * @property string|null $button_label
 * @property string|null $groups_claim
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConsoleOidcSetting extends Model
{
    /** @use HasFactory<ConsoleOidcSettingFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'enabled',
        'enforce',
        'issuer',
        'client_id',
        'client_secret',
        'scopes',
        'button_label',
        'groups_claim',
    ];

    /**
     * The cast decrypts on read, so any `toArray()` — a log context, an
     * exception dump — would hand the secret over in cleartext (the
     * `StripeSettings` defence).
     *
     * @var list<string>
     */
    protected $hidden = ['client_secret'];

    /**
     * The instance's row, or null when nobody has saved anything. Ordered so
     * a second row (which one operator per instance rules out) resolves
     * deterministically.
     */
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
            'enabled' => 'boolean',
            'enforce' => 'boolean',
            'client_secret' => 'encrypted',
        ];
    }

    protected static function newFactory(): ConsoleOidcSettingFactory
    {
        return ConsoleOidcSettingFactory::new();
    }
}
