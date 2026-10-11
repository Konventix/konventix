<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Commerce's read model of the event a registration belongs to (#359, R7).
 * Fed by `RegistrationSubmitted` and `RegistrationStandingAnnounced`; one
 * row per registration.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $registration_id
 * @property string $event_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RegistrationEvent extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'commerce_registration_events';

    protected $fillable = [
        'registration_id',
        'event_id',
    ];
}
