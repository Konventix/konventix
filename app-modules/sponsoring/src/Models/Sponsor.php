<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Sponsoring\Database\Factories\SponsorFactory;

/**
 * A sponsor as its brand presents it (event sponsors design D-SPO-01): a
 * name, a link, a light logo and an optional dark one — both media-library
 * ULIDs (ADR-0035) — a Markdown description in the brand's language, and
 * whether it is currently shown.
 *
 * `active` is not a delete: an inactive sponsor stays on the events that
 * have already ended (D-SPO-04) and can be switched back on.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $name
 * @property string $url
 * @property string $logo_media_id
 * @property string|null $logo_dark_media_id
 * @property string|null $description
 * @property bool $active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Sponsor extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<SponsorFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['name', 'url', 'logo_media_id', 'logo_dark_media_id', 'description', 'active'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function newFactory(): SponsorFactory
    {
        return SponsorFactory::new();
    }
}
