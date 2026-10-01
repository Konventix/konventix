<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A signed-in member's theme for one brand (D-THM-07), and the brand's
 * generation when it was made: after a reset (D-THM-06) the rows are gone,
 * and the browser ignores any choice from an older generation.
 *
 * @property string $id
 * @property string $user_id
 * @property string $brand_id
 * @property string $theme_id
 * @property int $generation
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class UserThemeChoice extends Model
{
    use BelongsToBrand, HasUlids;

    /** `brand_id` is set from the brand, never mass-assigned. */
    protected $fillable = ['user_id', 'theme_id', 'generation'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'generation' => 'integer',
        ];
    }
}
