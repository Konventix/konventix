<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * The label fields a holder chose for one admission (#655, D-BDG-03).
 * `holder_user_id` records who chose: once the admission has another holder
 * the row no longer applies and the defaults are back.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $admission_id
 * @property string $holder_user_id
 * @property array<string, bool> $fields
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class BadgeSetting extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'admission_badge_settings';

    protected $fillable = ['admission_id', 'holder_user_id', 'fields'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['fields' => 'array'];
    }
}
