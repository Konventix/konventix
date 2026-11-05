<?php

declare(strict_types=1);

namespace Konventix\Registration\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Registration's read model of the live tickets behind its registrations
 * (#682, ADR-0064 amendment): one row per `issued` or `assigned` admission of
 * a registration, and the person named on it, if anyone is. Admission owns
 * the tickets and this module may not read its tables (ADR-0004), so
 * `Listeners\ProjectHeldTicket` projects them from Admission's public events;
 * `Attendees\PublicAttendees` reads only this table, joined to the
 * registrations and registrants this module owns.
 *
 * Rows exist only through the projection, so there is no factory: a test
 * emits Admission's events. The key is the admission's own ULID, assigned from
 * the payload, hence neither `HasUlids` nor an incrementing key.
 *
 * @property string $admission_id
 * @property string $brand_id
 * @property string $event_id
 * @property string $registration_id
 * @property string|null $holder_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class HeldTicket extends Model
{
    use BelongsToBrand;

    protected $table = 'registration_held_tickets';

    protected $primaryKey = 'admission_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /** `brand_id` is absent on purpose: the projector states it with `forceFill()` (ADR-0010). */
    protected $fillable = ['admission_id', 'event_id', 'registration_id', 'holder_user_id'];
}
