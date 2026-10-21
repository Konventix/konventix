<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Competition's read model of confirmed registrations, and the one place the
 * entry gate is defined (`userMayEnter()`).
 *
 * **Since D-CMP-40 (Round 11) the gate no longer reads this table.** A person
 * may enter, join a team, found a team or register interest when they hold a
 * non-revoked admission in their own name for the event (crew admissions
 * count): the ticket, never the booking. The registration leg of D-CMP-05 as
 * amended by #330 is gone, so a confirmed registration alone opens nothing.
 * The rows are still projected from Registration's contract events
 * (`Projections\ProjectEligibleRegistration`, ADR-0004, ADR-0006), but
 * nothing reads them for a decision any more; dropping the projection, its
 * table and its erasure steps is a follow-up (TODO.md, "Owed").
 *
 * Two events fed it because neither alone sufficed: `RegistrationSubmitted`
 * carries the registrant's user id but not confirmation, and
 * `RegistrationConfirmed` carries confirmation but not the user.
 *
 * Whether the admission was *scanned* at the door is still not asked at
 * signup: that stays §6's `requires_event_check_in`, and Competition records a
 * tournament check-in via `Entrant::$checked_in_at`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $registration_id
 * @property string $event_id
 * @property string|null $user_id
 * @property bool $is_confirmed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EligibleRegistration extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'competition_eligible_registrations';

    protected $fillable = ['registration_id', 'event_id', 'user_id', 'is_confirmed'];

    /**
     * The §5.1 gate (D-CMP-40): whether this user holds a non-revoked
     * admission in their own name for the event. Crew admissions count; a
     * confirmed registration without a ticket in the person's name does not.
     * Every call site asks this method and nothing else, so the gate has one
     * definition.
     *
     * The fact is read from Competition's own presence projection
     * (`AdmissionPresence`, ADR-0004), never from Admission's tables.
     *
     * TODO(ADR-0085, D-PLT-23): once Platform's `TicketHolding` contract is
     * bound by Admission, ask it here instead and let the presence projection
     * serve only the door (§6). Until then this stays the projection.
     */
    public static function userMayEnter(string $brandId, string $eventId, string $userId): bool
    {
        return AdmissionPresence::holdsAdmission($brandId, $eventId, $userId);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_confirmed' => 'boolean'];
    }
}
