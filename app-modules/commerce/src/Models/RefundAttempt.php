<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A refund keyed by a reduction that went to the provider without a token's
 * ledger behind it (#749). Written only by `RefundAttempts`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $order_id
 * @property string $attempt_key
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RefundAttempt extends Model
{
    use BelongsToBrand;
    use HasUlids;

    /** The provider was or may have been asked; nobody knows the outcome. Blocks a second ask. */
    public const string ASKED = 'asked';

    /** A person confirmed at the provider that the money moved. Still blocks a second ask. */
    public const string PAID = 'paid';

    protected $guarded = [];
}
