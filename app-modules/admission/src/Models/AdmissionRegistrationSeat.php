<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A place a registration holds without a ticket binding, as Admission knows
 * it (#103, ADR-0004): one row per confirmed booking that names a
 * registration and no admission. Maintained by `Listeners\ProjectAdmissionSeat`;
 * no factory, a test emits `ResourceBookingConfirmed`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $booking_id
 * @property string $registration_id
 * @property string $event_id
 * @property string|null $resource_type_id
 * @property string|null $resource_type_name
 * @property string|null $place_ref
 * @property string $place_label
 * @property string|null $seat_row_id
 * @property string|null $seat_row_label
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AdmissionRegistrationSeat extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $fillable = ['booking_id', 'registration_id', 'event_id', 'resource_type_id', 'resource_type_name', 'place_ref', 'place_label', 'seat_row_id', 'seat_row_label'];
}
