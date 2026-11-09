<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of the money ledger of an API token (#743). Written only by
 * `ApiTokenMoneyLimit`.
 *
 * @property string $id
 * @property string $api_token_id
 * @property string $movement_key
 * @property string $action
 * @property string $subject_kind
 * @property string $subject_ref
 * @property string|null $brand_id
 * @property int $amount_cents
 * @property string $currency
 * @property string $status
 * @property Carbon|null $created_at
 */
class ApiTokenMoneyMovement extends Model
{
    use HasUlids;

    public const string RESERVED = 'reserved';

    public const string CONFIRMED = 'confirmed';

    public const string RELEASED = 'released';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'confirmed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }
}
