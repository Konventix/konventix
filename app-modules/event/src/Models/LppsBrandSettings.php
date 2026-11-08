<?php

declare(strict_types=1);

namespace Konventix\Event\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A brand's LAN Party Publishing settings (D-PUB-02, #757): the switch that
 * makes `/.well-known/lan-party.json` answer, and the organisation's Steam
 * group and Discord invite. At most one row per brand; a brand without one
 * has LPPS off.
 *
 * `forBrand()` hands back an unsaved, defaulted instance when nothing was
 * saved yet (the idiom `CommerceBrandSettings::forBrand()` uses). It escapes
 * `BrandScope`: the console runs on the admin host, which resolves no brand
 * (ADR-0029).
 *
 * @property string $id
 * @property string $brand_id
 * @property bool $enabled
 * @property string|null $steam_group_url
 * @property string|null $discord_invite_url
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LppsBrandSettings extends Model
{
    use BelongsToBrand, HasUlids;

    protected $table = 'lpps_brand_settings';

    protected $fillable = [
        'enabled',
        'steam_group_url',
        'discord_invite_url',
    ];

    /** Readable on the unsaved instance `forBrand()` returns (strict models). */
    protected $attributes = [
        'enabled' => false,
        'steam_group_url' => null,
        'discord_invite_url' => null,
    ];

    public static function forBrand(string $brandId): self
    {
        $existing = self::withoutBrandScope()->where('brand_id', $brandId)->first();

        if ($existing !== null) {
            return $existing;
        }

        $settings = new self;
        $settings->brand_id = $brandId;

        return $settings;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
