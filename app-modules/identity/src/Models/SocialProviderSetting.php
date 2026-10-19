<?php

declare(strict_types=1);

namespace Konventix\Identity\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Identity\Database\Factories\SocialProviderSettingFactory;
use Konventix\Identity\Enums\SocialAction;

/**
 * One layer of a sign-in provider's settings (#533, ADR-0082): the operator's
 * row (`brand_id` null) or one brand's override. Null switches inherit.
 *
 * Deliberately not `BelongsToBrand`: the operator row has no brand, and on
 * the admin host `BrandScope` would harden every read to nothing. `brand_id`
 * is part of the row's key and is read explicitly by
 * `Social\SocialProviderSettings`, never as a tenancy scope.
 *
 * `client_secret` and `api_key` are `encrypted` (APP_KEY) and hidden from
 * serialisation; `client_id` is plain, hidden as well, and never sent to a page.
 *
 * @property string $id
 * @property string|null $brand_id
 * @property string $provider
 * @property bool|null $signup
 * @property bool|null $login
 * @property bool|null $link
 * @property string|null $client_id
 * @property string|null $client_secret
 * @property string|null $api_key
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class SocialProviderSetting extends Model
{
    /** @use HasFactory<SocialProviderSettingFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'brand_id',
        'provider',
        'signup',
        'login',
        'link',
        'client_id',
        'client_secret',
        'api_key',
    ];

    /** @var list<string> */
    protected $hidden = ['client_id', 'client_secret', 'api_key'];

    public function switchFor(SocialAction $action): ?bool
    {
        return match ($action) {
            SocialAction::Signup => $this->signup,
            SocialAction::Login => $this->login,
            SocialAction::Link => $this->link,
        };
    }

    public function credential(string $field): ?string
    {
        return match ($field) {
            'client_id' => $this->client_id,
            'client_secret' => $this->client_secret,
            'api_key' => $this->api_key,
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signup' => 'boolean',
            'login' => 'boolean',
            'link' => 'boolean',
            'client_secret' => 'encrypted',
            'api_key' => 'encrypted',
        ];
    }

    protected static function newFactory(): SocialProviderSettingFactory
    {
        return SocialProviderSettingFactory::new();
    }
}
